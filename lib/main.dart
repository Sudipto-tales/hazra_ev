import 'dart:async';
import 'package:flutter/material.dart';
import 'features/auth/role_select_page.dart';
import 'package:flutter/services.dart';

import 'app.dart';
import 'core/config/api_config.dart';
import 'data/api/api_client.dart';
import 'data/api/token_store.dart';
import 'data/company_directory.dart';
import 'data/mock/day_lock_store.dart';
import 'data/mock/account_deletion_store.dart';
import 'data/mock/holiday_store.dart';
import 'data/mock/product_store.dart';
import 'data/repositories/admin_repository.dart';
import 'data/repositories/employee_repository.dart';
import 'data/repositories/http_admin_repository.dart';
import 'data/repositories/http_employee_repository.dart';
import 'data/repositories/mock_admin_repository.dart';
import 'data/repositories/mock_employee_repository.dart';
import 'data/repositories/tracking_repository.dart';
import 'features/profile/app_info.dart';
import 'services/background_reliability.dart';
import 'services/location_service.dart';
import 'services/odometer_store.dart';
import 'services/session_notification_service.dart';
import 'state/app_scope.dart';
import 'state/notification_center.dart';
import 'state/settings_controller.dart';
import 'state/tracking_controller.dart';

/// Composition root.
///
/// Defaults to the live API at [ApiConfig.baseUrl] — `localhost:8000`. The
/// mock repositories are still wired and one flag away, so the UI can be
/// worked on with no server running:
///
/// ```sh
/// flutter run                                   # live API on localhost
/// flutter run --dart-define=USE_MOCKS=true      # offline, static fixtures
/// flutter run --dart-define=API_HOST=10.0.2.2   # Android emulator
/// ```
Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  // Read the real build identity (version + build number) once, so every
  // screen and the login device payload render the live value from pubspec.
  await AppInfo.init();
  await SystemChrome.setPreferredOrientations(<DeviceOrientation>[
    DeviceOrientation.portraitUp,
    DeviceOrientation.portraitDown,
  ]);

  debugPrint('[hazra-ev] ${ApiConfig.describe()}');

  final NotificationCenter notifications = NotificationCenter();

  final EmployeeRepository repository;
  final AdminRepository adminRepository;

  /// The tracking write path — sessions, fixes and device health. Separate
  /// from the two read repositories because it is driven by the device's own
  /// state machine and its offline queue, not by a screen asking for data.
  final TrackingRepository trackingRepository;

  ApiClient? api;

  if (ApiConfig.useMocks) {
    // One catalogue, one notification feed and one day lock shared by both
    // repositories, so a product the admin lists is immediately visible on the
    // employee side — and a day the admin reopens is workable again. Against
    // the real API the server does this instead.
    final ProductStore productStore = ProductStore();
    final DayLockStore dayLock = DayLockStore();
    final AccountDeletionStore deletions = AccountDeletionStore();
    // One non-working calendar shared by both repositories, so a holiday the
    // admin adds immediately blocks the employee's Start Work. The server owns
    // this against the real API.
    final HolidayStore holidays = HolidayStore();

    repository = MockEmployeeRepository(
      products: productStore,
      notifications: notifications,
      dayLock: dayLock,
      deletions: deletions,
      holidays: holidays,
    );
    adminRepository = MockAdminRepository(
      products: productStore,
      notifications: notifications,
      dayLock: dayLock,
      deletions: deletions,
      holidays: holidays,
    );
    // Nothing to write to. The no-op hands the device's own session id back,
    // so the offline build behaves exactly as it did before the write path.
    trackingRepository = const NoopTrackingRepository();
  } else {
    final TokenStore tokens = await TokenStore.open();

    api = ApiClient(tokens: tokens);

    repository = HttpEmployeeRepository(api);
    adminRepository = HttpAdminRepository(api);
    trackingRepository = HttpTrackingRepository(api);
  }

  // Id → name for companies and branches, backed by `GET /companies`. Built
  // from whichever repository is live so the mock build resolves names too.
  final CompanyDirectory companies =
      CompanyDirectory(() => repository.companies());

  // Real device GPS against the live API; simulated fixes only behind
  // USE_MOCKS. Tracking is the one feature where a mock left switched on would
  // silently invent the whole record of the day.
  final LocationService locationService =
      ApiConfig.useMocks ? MockLocationService() : GeoLocationService();

  // The ongoing Android notification: live session timer + Pause / End Day.
  // Also owns the location foreground service that keeps the GPS stream alive
  // with the screen off (no-op on iOS). Mocks never post a real notification.
  final SessionNotificationService sessionNotifications =
      SessionNotificationService();
  if (!ApiConfig.useMocks) {
    await sessionNotifications.init();
  }

  final TrackingController tracking = TrackingController(
    repository: repository,
    locationService: locationService,
    trackingRepository: trackingRepository,
    sessionNotifications: ApiConfig.useMocks ? null : sessionNotifications,
    // The open session's odometer survives the process being killed. Real GPS
    // only, like the location queue it sits beside.
    odometerStore: ApiConfig.useMocks ? null : SharedPrefsOdometerStore(),
  );

  // Notification buttons come back here on the main isolate: Pause stops the
  // current session headless; End Day brings the app forward (done in the
  // service isolate) and asks Home to open the closeout form.
  sessionNotifications.actions.listen((SessionNotificationAction action) {
    switch (action) {
      case SessionNotificationAction.pause:
        unawaited(tracking.pauseSession());
      case SessionNotificationAction.endDay:
        tracking.requestEndDay();
    }
  });

  if (api != null) {
    api.onAccountDeleted = () {
      unawaited(tracking.terminateDeletedAccount());
      appNavigatorKey.currentState?.pushAndRemoveUntil(
        MaterialPageRoute<void>(
            builder: (_) => const RoleSelectPage(
                notice:
                    'Your account has been deleted. You can no longer sign in.')),
        (Route<dynamic> route) => false,
      );
    };
    api.onSessionExpired = () {
      unawaited(locationService.stopTracking());
      appNavigatorKey.currentState?.pushAndRemoveUntil(
        MaterialPageRoute<void>(builder: (_) => const RoleSelectPage()),
        (Route<dynamic> route) => false,
      );
    };
  }

  // The queue's way out. Only the real GPS service has a queue worth draining;
  // the mock's is simulated and has nothing to upload. The controller is the
  // uploader because it is the only thing that knows which server session a
  // device-side session id belongs to.
  if (locationService is GeoLocationService) {
    locationService.attachUploader(tracking.uploadQueuedFixes);
  }

  // The repository is what makes preferences server-backed: open() pulls
  // GET /me/preferences and every later setter flushes a partial PATCH.
  // Without it the controller is a local cache and nothing more.
  final SettingsController settings =
      await SettingsController.open(repository: repository);

  runApp(
    AppScope(
      repository: repository,
      adminRepository: adminRepository,
      companies: companies,
      trackingRepository: trackingRepository,
      locationService: locationService,
      // Real only against real GPS; the mock build never nags about battery.
      backgroundReliability: ApiConfig.useMocks
          ? const NoopBackgroundReliability()
          : AndroidBackgroundReliability(),
      tracking: tracking,
      settings: settings,
      notifications: notifications,
      api: api,
      child: const TrackingApp(),
    ),
  );
}
