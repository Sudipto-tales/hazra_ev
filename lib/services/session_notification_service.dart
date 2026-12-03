import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter_foreground_task/flutter_foreground_task.dart';

import '../core/theme/app_colors.dart';

/// An action the employee triggers from the ongoing session notification.
enum SessionNotificationAction { pause, endDay }

const String _kPauseButtonId = 'pause';
const String _kEndDayButtonId = 'end_day';

/// Main isolate → service isolate: "the tracker is alive". See
/// [_SessionTaskHandler] for what the service does when these stop.
const String _kAlivePing = 'tracker_alive';

/// How often [SessionNotificationService.update] (called once a second) sends
/// [_kAlivePing]. Every tick would work; every tenth is plenty.
const int _kPingEveryNUpdates = 10;

/// The service isolate checks for pings this often…
const int _kWatchIntervalMs = 30000;

/// …and treats the tracker as gone after this much silence. Three missed
/// ping windows, so a briefly busy main isolate is never misread as dead.
const Duration _kTrackerSilenceLimit = Duration(seconds: 90);
const String _kChannelId = 'work_session';
const int _kServiceId = 42;

/// Name of the `<meta-data>` entry in `AndroidManifest.xml` that points at the
/// status-bar icon. The plugin resolves the drawable by this name at runtime
/// (`ForegroundService.getIconResId`), so the two strings must match exactly.
///
/// It has to be passed on **every** call that builds the notification. With no
/// icon the plugin falls back to `appInfo.icon` — the launcher icon — and
/// `setSmallIcon()` on API 21+ keeps only the alpha channel of what it is
/// given. The launcher PNG is fully opaque, so that fallback renders as a
/// solid white block, not as the logo.
const String _kNotificationIconMetaData =
    'com.hazra.employeetracking.NOTIFICATION_ICON';

/// Owns the persistent Android notification that shows a **live session timer**
/// and **Pause / End Day** buttons while a work session is open.
///
/// It is a thin wrapper over `flutter_foreground_task`. Two jobs:
///
///  1. Run a *location* foreground service so the app process — and therefore
///     the main-isolate GPS stream in `TrackingController` — keeps running with
///     the screen off. This replaces geolocator's own foreground-service
///     notification, so there is exactly one ongoing notification, not two.
///  2. Post and keep updating that notification (the timer ticks once a second
///     from the controller's clock) and report button taps back to the main
///     isolate through [actions].
///
/// Android only. On every other platform all methods are no-ops: iOS has no
/// equivalent ongoing foreground notification, and tracking there only runs
/// while the app is open.
class SessionNotificationService {
  SessionNotificationService();

  final StreamController<SessionNotificationAction> _actions =
      StreamController<SessionNotificationAction>.broadcast();

  /// Button taps coming back from the notification, delivered on the main
  /// isolate. `main.dart` listens and drives the controller.
  Stream<SessionNotificationAction> get actions => _actions.stream;

  bool get _supported => defaultTargetPlatform == TargetPlatform.android;

  bool _initialized = false;
  // Cached so the per-second [update] does not make a platform round-trip just
  // to ask whether the service is up.
  bool _running = false;

  void _onData(Object data) {
    switch (data) {
      case _kPauseButtonId:
        _actions.add(SessionNotificationAction.pause);
      case _kEndDayButtonId:
        _actions.add(SessionNotificationAction.endDay);
    }
  }

  /// Wires the isolate port and notification channel. Safe to call more than
  /// once; only the first call does the work. Call it once at startup.
  Future<void> init() async {
    if (!_supported || _initialized) return;
    _initialized = true;

    FlutterForegroundTask.initCommunicationPort();
    FlutterForegroundTask.addTaskDataCallback(_onData);

    FlutterForegroundTask.init(
      androidNotificationOptions: AndroidNotificationOptions(
        channelId: _kChannelId,
        channelName: 'Work session tracking',
        channelDescription:
            'Shows your running session timer while your location is recorded.',
        // LOW keeps the notification silent and non-intrusive while still
        // ongoing; onlyAlertOnce stops the once-a-second timer update from
        // buzzing or re-announcing.
        channelImportance: NotificationChannelImportance.LOW,
        priority: NotificationPriority.LOW,
        onlyAlertOnce: true,
      ),
      iosNotificationOptions: const IOSNotificationOptions(
        showNotification: false,
        playSound: false,
      ),
      foregroundTaskOptions: ForegroundTaskOptions(
        // The timer is pushed from the main isolate on the controller's own
        // one-second clock. The service isolate's only repeat job is the
        // liveness watch in [_SessionTaskHandler.onRepeatEvent].
        eventAction: ForegroundTaskEventAction.repeat(_kWatchIntervalMs),
        // Resilience. GPS lives in the main isolate, so a service that comes
        // back on its own cannot record by itself — but it can put an
        // actionable "tap to resume" notification in front of the employee
        // instead of silently losing the rest of the day. The plugin only
        // auto-starts a service that was not stopped properly (i.e. a session
        // was still open), so none of these fire after End Day / Pause.
        //  * autoRunOnBoot: phone restarted mid-session.
        //  * autoRunOnMyPackageReplaced: app self-updated mid-session.
        //  * allowAutoRestart: process killed by the OEM battery manager; the
        //    plugin re-raises the service ~5 s later (needs the battery
        //    optimisation exemption on Android 12+ to be allowed to).
        //  * stopWithTask false: swiping the app from Recents must not end the
        //    service with it.
        autoRunOnBoot: true,
        autoRunOnMyPackageReplaced: true,
        allowAutoRestart: true,
        stopWithTask: false,
        allowWakeLock: true,
        // Uploads every few minutes with the screen off; without the lock
        // some OEMs park the Wi-Fi radio and the batch silently waits.
        allowWifiLock: true,
      ),
    );
  }

  /// Starts (or, if already up, refreshes) the ongoing notification for an open
  /// session. Idempotent.
  Future<void> start(Duration elapsed) async {
    if (!_supported) return;
    await init();

    try {
      // Android 13+ gates the notification behind a runtime permission.
      final NotificationPermission permission =
          await FlutterForegroundTask.checkNotificationPermission();
      if (permission != NotificationPermission.granted) {
        await FlutterForegroundTask.requestNotificationPermission();
      }

      if (await FlutterForegroundTask.isRunningService) {
        _running = true;
        await update(elapsed);
        return;
      }

      final ServiceRequestResult result =
          await FlutterForegroundTask.startService(
        serviceId: _kServiceId,
        serviceTypes: const <ForegroundServiceTypes>[
          ForegroundServiceTypes.location,
        ],
        notificationTitle: 'Work session running',
        notificationText: _timerLine(elapsed),
        notificationIcon: _icon(),
        notificationButtons: _buttons(),
        callback: startSessionNotificationCallback,
      );

      _running = result is ServiceRequestSuccess;
      if (!_running) {
        debugPrint('[session-notif] start failed: $result');
      }
    } catch (e) {
      // The notification is a comfort, never the tracking itself — a failure
      // here must never take a work session down with it.
      debugPrint('[session-notif] start error: $e');
    }
  }

  int _updates = 0;

  /// Pushes the latest elapsed time into the live notification.
  ///
  /// Doubles as the tracker's heartbeat: every [_kPingEveryNUpdates] calls it
  /// tells the service isolate the main isolate (and its GPS stream) is alive.
  Future<void> update(Duration elapsed) async {
    if (!_supported || !_running) return;
    if (_updates++ % _kPingEveryNUpdates == 0) {
      try {
        FlutterForegroundTask.sendDataToTask(_kAlivePing);
      } catch (_) {}
    }
    try {
      await FlutterForegroundTask.updateService(
        notificationTitle: 'Work session running',
        notificationText: _timerLine(elapsed),
        // Not optional here. updateService rebuilds the whole notification,
        // and this runs once a second from the controller's clock — omit the
        // icon and the correct one would be replaced by the launcher-icon
        // fallback (a white block) on the very next tick.
        notificationIcon: _icon(),
        notificationButtons: _buttons(),
      );
    } catch (e) {
      debugPrint('[session-notif] update error: $e');
    }
  }

  /// Tears the notification and foreground service down when the session ends.
  Future<void> stop() async {
    if (!_supported || !_initialized) return;
    _running = false;
    try {
      if (await FlutterForegroundTask.isRunningService) {
        await FlutterForegroundTask.stopService();
      }
    } catch (e) {
      debugPrint('[session-notif] stop error: $e');
    }
  }

  /// [AppColors.primary] is the accent Android paints behind the silhouette
  /// in the expanded notification. The silhouette itself is always white —
  /// the alpha mask is all `setSmallIcon` keeps.
  NotificationIcon _icon() => const NotificationIcon(
        metaDataName: _kNotificationIconMetaData,
        backgroundColor: AppColors.primary,
      );

  List<NotificationButton> _buttons() => const <NotificationButton>[
        NotificationButton(id: _kPauseButtonId, text: 'Pause'),
        NotificationButton(id: _kEndDayButtonId, text: 'End Day'),
      ];

  String _timerLine(Duration d) {
    String two(int n) => n.toString().padLeft(2, '0');
    final String clock =
        '${two(d.inHours)}:${two(d.inMinutes.remainder(60))}:${two(d.inSeconds.remainder(60))}';
    return '$clock · your route is being recorded';
  }

  void dispose() {
    if (_supported) {
      FlutterForegroundTask.removeTaskDataCallback(_onData);
    }
    _actions.close();
  }
}

/// Entry point for the foreground-service isolate.
///
/// Its only job is to forward notification-button taps to the main isolate
/// (where `TrackingController` lives) and to bring the app forward for End Day,
/// which needs the in-app closeout form.
@pragma('vm:entry-point')
void startSessionNotificationCallback() {
  FlutterForegroundTask.setTaskHandler(_SessionTaskHandler());
}

/// Runs in the service isolate, which outlives the main (UI + GPS) isolate.
///
/// Watches the main isolate's alive pings. When they stop — the app was swiped
/// from Recents, or the OEM killed the process and the plugin brought only the
/// service back — the GPS stream is gone with it, and the notification's
/// "your route is being recorded" would be a lie. So the notification is
/// flipped to an honest "Tracking stopped — tap to resume": the tap opens the
/// app, which reloads the open session from the server and resumes tracking
/// (`TrackingController.load`), and its first update restores the normal
/// notification.
class _SessionTaskHandler extends TaskHandler {
  DateTime _lastAlive = DateTime.now();
  bool _interrupted = false;

  @override
  Future<void> onStart(DateTime timestamp, TaskStarter starter) async {
    _lastAlive = timestamp;
    // Started by the system means auto-restart, boot or app update: there is
    // no main isolate tracking anything right now.
    if (starter == TaskStarter.system) await _markInterrupted();
  }

  @override
  void onRepeatEvent(DateTime timestamp) {
    if (_interrupted) return;
    if (timestamp.difference(_lastAlive) > _kTrackerSilenceLimit) {
      unawaited(_markInterrupted());
    }
  }

  @override
  void onReceiveData(Object data) {
    if (data != _kAlivePing) return;
    _lastAlive = DateTime.now();
    // The main isolate is back and its own per-second update already restores
    // the normal notification; just stop treating it as interrupted.
    _interrupted = false;
  }

  Future<void> _markInterrupted() async {
    _interrupted = true;
    try {
      await FlutterForegroundTask.updateService(
        notificationTitle: 'Tracking stopped',
        notificationText: 'Tap to resume recording your route',
        notificationIcon: const NotificationIcon(
          metaDataName: _kNotificationIconMetaData,
          backgroundColor: AppColors.primary,
        ),
        // Pause / End Day post to a main isolate that is not there.
        notificationButtons: const <NotificationButton>[],
      );
    } catch (_) {}
    // Best effort. Android 10+ usually blocks a background activity start,
    // in which case the notification above is the way back.
    FlutterForegroundTask.launchApp();
  }

  @override
  Future<void> onDestroy(DateTime timestamp, bool isTimeout) async {}

  @override
  void onNotificationButtonPressed(String id) {
    // Ending the day needs the six-field closeout form, so surface the app;
    // Pause runs headless on the main isolate.
    if (id == _kEndDayButtonId) {
      FlutterForegroundTask.launchApp();
    }
    FlutterForegroundTask.sendDataToMain(id);
  }

  @override
  void onNotificationPressed() {
    FlutterForegroundTask.launchApp();
  }
}
