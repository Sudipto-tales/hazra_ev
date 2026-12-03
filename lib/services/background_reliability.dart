import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_foreground_task/flutter_foreground_task.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Brand-specific "let the app keep running" steps.
///
/// Battery-optimisation exemption is the Android-standard half of keeping the
/// tracker alive; the other half lives in each manufacturer's own settings
/// (MIUI Autostart, ColorOS Auto launch, Funtouch background power, One UI
/// sleeping apps). Those screens are not public API, so the steps are text and
/// the button is a best-effort jump that falls back to the app's settings.
@immutable
class OemGuidance {
  const OemGuidance({
    required this.brand,
    required this.steps,
    required this.buttonLabel,
  });

  /// As shown to the employee, e.g. "Xiaomi / Redmi / POCO".
  final String brand;

  /// Short, imperative, in the order to do them.
  final List<String> steps;

  /// Label of the button that opens the brand's own screen.
  final String buttonLabel;
}

/// The guidance for a `Build.MANUFACTURER` value, or null for brands that
/// need nothing beyond the battery exemption (Pixel, Motorola, Nokia...).
OemGuidance? oemGuidanceFor(String? manufacturer) {
  final String m = (manufacturer ?? '').trim().toLowerCase();
  const String lock = 'In Recents, lock Hazra EV (long-press or pull down).';
  switch (m) {
    case 'xiaomi' || 'redmi' || 'poco':
      return const OemGuidance(
        brand: 'Xiaomi / Redmi / POCO',
        steps: <String>[
          'Turn on Autostart for Hazra EV.',
          'Battery saver: set to "No restrictions".',
          lock,
        ],
        buttonLabel: 'Open Autostart',
      );
    case 'vivo' || 'iqoo':
      return const OemGuidance(
        brand: 'Vivo / iQOO',
        steps: <String>[
          'Allow Auto-start / background start for Hazra EV.',
          'Battery: allow high background power use.',
          lock,
        ],
        buttonLabel: 'Open Auto-start',
      );
    case 'oppo' || 'realme' || 'oneplus':
      return const OemGuidance(
        brand: 'Oppo / Realme / OnePlus',
        steps: <String>[
          'Allow Auto launch for Hazra EV.',
          'Battery: allow background activity.',
          lock,
        ],
        buttonLabel: 'Open Auto launch',
      );
    case 'samsung':
      return const OemGuidance(
        brand: 'Samsung',
        steps: <String>[
          'App battery: set to "Unrestricted".',
          'Remove Hazra EV from Sleeping / Deep sleeping apps.',
        ],
        buttonLabel: 'Open battery settings',
      );
    case 'huawei' || 'honor':
      return const OemGuidance(
        brand: 'Huawei / Honor',
        steps: <String>[
          'App launch: manage manually and allow all three options.',
          lock,
        ],
        buttonLabel: 'Open App launch',
      );
  }
  return null;
}

/// Where [BackgroundReliability.openOemSettings] ended up.
enum OemSettingsResult {
  /// The manufacturer's own autostart / battery screen opened.
  oem,

  /// Fell back to this app's system settings page.
  appSettings,

  /// Nothing could be opened (or not Android).
  none,
}

/// Keeping the tracker alive in the background: battery-optimisation
/// exemption, OEM autostart guidance, and the once-a-day Start Day prompt.
///
/// Abstract so widget trees in tests get [NoopBackgroundReliability] (which
/// reports "all good") without binding platform channels.
abstract class BackgroundReliability {
  const BackgroundReliability();

  /// Whether this platform has anything to configure at all.
  bool get isSupported;

  /// True when the OS will not apply Doze / app-standby limits to the app.
  Future<bool> isIgnoringBatteryOptimizations();

  /// Shows the system "Let app always run in background?" dialog. Resolves
  /// to the state after the employee answered.
  Future<bool> requestIgnoreBatteryOptimization();

  /// Brand steps for this phone, or null.
  Future<OemGuidance?> oemGuidance();

  /// Opens the brand's autostart / battery screen, falling back to app
  /// settings.
  Future<OemSettingsResult> openOemSettings();

  /// The Start Day soft prompt: true when the exemption is missing and the
  /// employee has not been asked today. Never blocks Start Day.
  Future<bool> shouldPromptOnStartDay();

  /// Records that the Start Day prompt was shown today.
  Future<void> markPrompted();
}

/// Everything already fine; for tests, mocks and non-Android platforms.
class NoopBackgroundReliability extends BackgroundReliability {
  const NoopBackgroundReliability();

  @override
  bool get isSupported => false;

  @override
  Future<bool> isIgnoringBatteryOptimizations() async => true;

  @override
  Future<bool> requestIgnoreBatteryOptimization() async => true;

  @override
  Future<OemGuidance?> oemGuidance() async => null;

  @override
  Future<OemSettingsResult> openOemSettings() async => OemSettingsResult.none;

  @override
  Future<bool> shouldPromptOnStartDay() async => false;

  @override
  Future<void> markPrompted() async {}
}

/// Production implementation. Battery calls go through flutter_foreground_task
/// (already a dependency); the manufacturer and the OEM screen jump go through
/// the app's own `hazra_ev/device` channel in `MainActivity.kt`, which is
/// lighter than adding device_info_plus for one string.
class AndroidBackgroundReliability extends BackgroundReliability {
  AndroidBackgroundReliability({
    MethodChannel channel = const MethodChannel('hazra_ev/device'),
    Future<SharedPreferences>? prefs,
    DateTime Function()? clock,
    @visibleForTesting Future<bool> Function()? batteryCheck,
  })  : _channel = channel,
        _prefs = prefs,
        _clock = clock ?? DateTime.now,
        _batteryCheck = batteryCheck;

  final Future<bool> Function()? _batteryCheck;
  final MethodChannel _channel;
  final Future<SharedPreferences>? _prefs;
  final DateTime Function() _clock;

  static const String _promptKey = 'tracking.battery_prompt_day.v1';

  String? _manufacturer;

  @override
  bool get isSupported => defaultTargetPlatform == TargetPlatform.android;

  Future<SharedPreferences> get _store =>
      _prefs ?? SharedPreferences.getInstance();

  String _today() {
    final DateTime d = _clock();
    return '${d.year}-${d.month.toString().padLeft(2, '0')}-'
        '${d.day.toString().padLeft(2, '0')}';
  }

  @override
  Future<bool> isIgnoringBatteryOptimizations() async {
    if (!isSupported) return true;
    try {
      final Future<bool> Function()? check = _batteryCheck;
      if (check != null) return await check();
      return await FlutterForegroundTask.isIgnoringBatteryOptimizations;
    } catch (e) {
      debugPrint('[reliability] battery check failed: $e');
      // Unknown is reported as fine: a prompt that cannot be acted on is noise.
      return true;
    }
  }

  @override
  Future<bool> requestIgnoreBatteryOptimization() async {
    if (!isSupported) return true;
    try {
      await FlutterForegroundTask.requestIgnoreBatteryOptimization();
    } catch (e) {
      debugPrint('[reliability] battery request failed: $e');
    }
    return isIgnoringBatteryOptimizations();
  }

  Future<String?> _readManufacturer() async {
    if (!isSupported) return null;
    if (_manufacturer != null) return _manufacturer;
    try {
      _manufacturer = await _channel.invokeMethod<String>('manufacturer');
    } catch (e) {
      debugPrint('[reliability] manufacturer lookup failed: $e');
    }
    return _manufacturer;
  }

  @override
  Future<OemGuidance?> oemGuidance() async =>
      oemGuidanceFor(await _readManufacturer());

  @override
  Future<OemSettingsResult> openOemSettings() async {
    if (!isSupported) return OemSettingsResult.none;
    try {
      final String? r = await _channel.invokeMethod<String>('openOemSettings');
      return switch (r) {
        'oem' => OemSettingsResult.oem,
        'app' => OemSettingsResult.appSettings,
        _ => OemSettingsResult.none,
      };
    } catch (e) {
      debugPrint('[reliability] open OEM settings failed: $e');
      return OemSettingsResult.none;
    }
  }

  @override
  Future<bool> shouldPromptOnStartDay() async {
    if (!isSupported) return false;
    if (await isIgnoringBatteryOptimizations()) return false;
    try {
      final SharedPreferences prefs = await _store;
      return prefs.getString(_promptKey) != _today();
    } catch (_) {
      return true;
    }
  }

  @override
  Future<void> markPrompted() async {
    try {
      final SharedPreferences prefs = await _store;
      await prefs.setString(_promptKey, _today());
    } catch (_) {}
  }
}
