import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../data/models/models.dart';

/// The open session's device odometer, as it stood at the last leg.
///
/// Persisted so the figure survives the process being killed mid-session. On
/// a cold start `TrackingController.load()` resumes from
/// `max(server figure, baselineKm + localKm)` and restores [anchor], so the
/// first fix after the restart measures the chord across the dead window.
///
/// Every fix the location service captured went through the odometer at
/// capture time (the controller listens to the same stream that feeds the
/// queue), so this figure already includes fixes still sitting in the
/// offline queue. That is why queued fixes restored from disk are never fed
/// into the odometer a second time.
@immutable
class OdometerState {
  const OdometerState({
    required this.sessionId,
    this.serverSessionId,
    required this.baselineKm,
    required this.localKm,
    this.anchor,
  });

  /// The device-side session id the fixes were recorded under (the open's
  /// `clientId` for a session started here, the server id for a resumed one).
  final String sessionId;

  /// What the server calls the session, when known. A cold start sees only
  /// the server id, so a session started on this device is matched on this.
  final String? serverSessionId;

  final double baselineKm;
  final double localKm;

  /// The fix the next leg is measured from. Null before the first real fix.
  final LocationLog? anchor;

  double get totalKm => baselineKm + localKm;

  /// True when this state belongs to the session the server calls [id].
  bool belongsTo(String id) => id == sessionId || id == serverSessionId;

  Map<String, dynamic> toJson() => <String, dynamic>{
        'sessionId': sessionId,
        if (serverSessionId != null) 'serverSessionId': serverSessionId,
        'baselineKm': baselineKm,
        'localKm': localKm,
        if (anchor != null) 'anchor': anchor!.toJson(),
      };

  static OdometerState fromJson(Map<String, dynamic> json) => OdometerState(
        sessionId: json['sessionId'] as String,
        serverSessionId: json['serverSessionId'] as String?,
        baselineKm: (json['baselineKm'] as num?)?.toDouble() ?? 0,
        localKm: (json['localKm'] as num?)?.toDouble() ?? 0,
        anchor: json['anchor'] is Map
            ? LocationLog.fromJson(
                Map<String, dynamic>.from(json['anchor'] as Map))
            : null,
      );
}

/// Durable backing for the open session's odometer. Abstracted for the same
/// reason as `LocationQueueStore`: tests run against [InMemoryOdometerStore]
/// without binding the `shared_preferences` plugin.
abstract class OdometerStore {
  Future<OdometerState?> load();
  Future<void> save(OdometerState state);
  Future<void> clear();
}

/// `shared_preferences`-backed store — the production implementation. One
/// small blob, replaced whole on a debounce.
class SharedPrefsOdometerStore implements OdometerStore {
  SharedPrefsOdometerStore({Future<SharedPreferences>? prefs})
      : _prefsOverride = prefs;

  static const String _key = 'tracking.open_session_odometer.v1';

  final Future<SharedPreferences>? _prefsOverride;

  // Lazy, so constructing the store never touches the plugin.
  Future<SharedPreferences> get _prefs =>
      _prefsOverride ?? SharedPreferences.getInstance();

  @override
  Future<OdometerState?> load() async {
    try {
      final String? raw = (await _prefs).getString(_key);
      if (raw == null) return null;
      return OdometerState.fromJson(jsonDecode(raw) as Map<String, dynamic>);
    } catch (e) {
      // Unreadable is worth nothing: the server figure is the fallback.
      debugPrint('[tracking] odometer load failed, discarding: $e');
      try {
        await (await _prefs).remove(_key);
      } catch (_) {}
      return null;
    }
  }

  @override
  Future<void> save(OdometerState state) async {
    await (await _prefs).setString(_key, jsonEncode(state.toJson()));
  }

  @override
  Future<void> clear() async {
    await (await _prefs).remove(_key);
  }
}

/// In-memory [OdometerStore] for tests. Round-trips through JSON so a test
/// exercises the same encode/decode a real restart would.
class InMemoryOdometerStore implements OdometerStore {
  InMemoryOdometerStore([OdometerState? initial])
      : _raw = initial == null ? null : jsonEncode(initial.toJson());

  String? _raw;
  int saves = 0;
  int clears = 0;

  OdometerState? get current => _raw == null
      ? null
      : OdometerState.fromJson(jsonDecode(_raw!) as Map<String, dynamic>);

  @override
  Future<OdometerState?> load() async => current;

  @override
  Future<void> save(OdometerState state) async {
    saves++;
    _raw = jsonEncode(state.toJson());
  }

  @override
  Future<void> clear() async {
    clears++;
    _raw = null;
  }
}
