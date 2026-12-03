import 'dart:async';

import 'package:employeetracking_mobile_app/core/config/tracking_config.dart';
import 'package:employeetracking_mobile_app/data/models/models.dart';
import 'package:employeetracking_mobile_app/data/repositories/mock_employee_repository.dart';
import 'package:employeetracking_mobile_app/data/repositories/tracking_repository.dart';
import 'package:employeetracking_mobile_app/services/location_service.dart';
import 'package:employeetracking_mobile_app/services/odometer_store.dart';
import 'package:employeetracking_mobile_app/state/tracking_controller.dart';
import 'package:flutter_test/flutter_test.dart';

/// The open session's odometer survives the process being killed.
///
/// Each "life" is a fresh [TrackingController] over the same
/// [InMemoryOdometerStore] — exactly what a cold start sees: nothing in
/// memory, only what reached disk.

class _ScriptedLocationService implements LocationService {
  TrackingConfig config = TrackingConfig.defaults;
  LocationLog? nextFix;

  final StreamController<LocationLog> _fixes =
      StreamController<LocationLog>.broadcast();
  final StreamController<SyncSnapshot> _sync =
      StreamController<SyncSnapshot>.broadcast();
  SyncSnapshot _syncValue = const SyncSnapshot(
      queued: 0, failed: 0, lastSyncedAt: null, isOnline: true);

  void emitFix(LocationLog fix) => _fixes.add(fix);

  void emitSync(SyncSnapshot s) {
    _syncValue = s;
    _sync.add(s);
  }

  @override
  void updateConfig(TrackingConfig next) => config = next;
  @override
  Future<LocationHealth> health() async => LocationHealth.ok;
  @override
  Future<LocationHealth> requestPermission({bool background = false}) async =>
      LocationHealth.ok;
  @override
  Future<LocationLog?> currentFix({required String sessionId}) async {
    final LocationLog? f = nextFix;
    if (f == null) return null;
    return _fix(f.id,
        lat: f.latitude, lng: f.longitude, at: f.recordedAt, session: sessionId);
  }

  @override
  Stream<LocationLog> track({required String sessionId}) =>
      _fixes.stream.where((LocationLog f) => f.sessionId == sessionId);
  @override
  Future<void> startTracking({required String sessionId}) async {}
  @override
  Future<void> stopTracking() async {}
  @override
  Stream<SyncSnapshot> syncState() async* {
    yield _syncValue;
    yield* _sync.stream;
  }

  @override
  Future<void> flushQueue() async {}
  @override
  MovementStatus get movement => MovementStatus.unknown;
  @override
  Stream<MovementStatus> movementState() async* {
    yield MovementStatus.unknown;
  }

  @override
  Stream<LocationHealth> healthState() async* {
    yield LocationHealth.ok;
  }

  Future<void> dispose() async {
    await _fixes.close();
    await _sync.close();
  }
}

class _ScriptedRepository extends MockEmployeeRepository {
  _ScriptedRepository() : super(latency: Duration.zero);

  double serverDistanceKm = 0;
  WorkStatus status = WorkStatus.notStarted;
  List<WorkSession> sessions = const <WorkSession>[];

  @override
  Future<HomeSnapshot> home() async => HomeSnapshot(
        status: status,
        movement: MovementStatus.unknown,
        locationHealth: LocationHealth.ok,
        sessions: sessions,
        summary: DaySummary.empty.copyWith(distanceKm: serverDistanceKm),
        activity: const <ActivityEvent>[],
        visits: const <CompanyVisit>[],
        stops: const <StopRecord>[],
        lastFix: null,
        sync: const SyncSnapshot(
            queued: 0, failed: 0, lastSyncedAt: null, isOnline: true),
      );

  @override
  Future<TrackingConfig> config() async => TrackingConfig.defaults;
}

class _FakeServer implements TrackingRepository {
  final List<String> pushedSessionIds = <String>[];
  final List<double?> pushedOdometers = <double?>[];

  @override
  Future<WorkSession> openSession({
    required String clientId,
    required LocationLog fix,
    DateTime? startedAt,
  }) async =>
      WorkSession(
        id: 'srv_1',
        index: 1,
        startTime: startedAt ?? fix.recordedAt,
        endTime: null,
        distanceKm: 0,
        locationPoints: 1,
        startLatitude: fix.latitude,
        startLongitude: fix.longitude,
      );

  @override
  Future<WorkSession> closeSession({
    required String sessionId,
    required SessionEndReason reason,
    LocationLog? fix,
    DateTime? endedAt,
    double? measuredDistanceKm,
  }) async =>
      WorkSession(
        id: sessionId,
        index: 1,
        startTime: DateTime.now(),
        endTime: DateTime.now(),
        distanceKm: measuredDistanceKm ?? 0,
        locationPoints: 0,
        startLatitude: 0,
        startLongitude: 0,
        endReason: reason,
      );

  @override
  Future<LocationSyncResult> pushLocations({
    required String sessionId,
    required List<LocationLog> fixes,
    double? measuredDistanceKm,
  }) async {
    pushedSessionIds.add(sessionId);
    pushedOdometers.add(measuredDistanceKm);
    return LocationSyncResult(
      accepted: fixes.map((LocationLog f) => f.id).toList(),
      rejected: const <RejectedFix>[],
    );
  }

  @override
  Future<void> reportHealth({
    required LocationHealth health,
    bool isOnline = true,
    String? permission,
  }) async {}
}

LocationLog _fix(
  String id, {
  required double lat,
  required double lng,
  required DateTime at,
  String session = '',
}) =>
    LocationLog(
      id: id,
      sessionId: session,
      latitude: lat,
      longitude: lng,
      accuracy: 8,
      speedKmh: 20,
      recordedAt: at,
      syncState: SyncState.queued,
    );

WorkSession _openOnServer(String id, double km, DateTime start) => WorkSession(
      id: id,
      index: 1,
      startTime: start,
      endTime: null,
      distanceKm: km,
      locationPoints: 3,
      startLatitude: 23.24,
      startLongitude: 87.86,
    );

Future<void> _settle() => Future<void>.delayed(const Duration(milliseconds: 20));

void main() {
  // 0.01° of latitude is ~1.11 km.
  const double hop = 1.112;
  final DateTime t0 = DateTime.now().subtract(const Duration(hours: 1));

  late InMemoryOdometerStore store;
  late List<_ScriptedLocationService> locations;
  late List<TrackingController> controllers;

  setUp(() {
    store = InMemoryOdometerStore();
    locations = <_ScriptedLocationService>[];
    controllers = <TrackingController>[];
  });

  tearDown(() async {
    for (final TrackingController c in controllers) {
      c.dispose();
    }
    for (final _ScriptedLocationService l in locations) {
      await l.dispose();
    }
  });

  ({TrackingController tracking, _ScriptedLocationService location,
      _ScriptedRepository repo, _FakeServer server}) life() {
    final _ScriptedLocationService location = _ScriptedLocationService();
    final _ScriptedRepository repo = _ScriptedRepository();
    final _FakeServer server = _FakeServer();
    final TrackingController tracking = TrackingController(
      repository: repo,
      locationService: location,
      trackingRepository: server,
      odometerStore: store,
      odometerPersistDebounce: const Duration(milliseconds: 1),
    );
    locations.add(location);
    controllers.add(tracking);
    return (tracking: tracking, location: location, repo: repo, server: server);
  }

  /// Life 1: start on the device, open lands as srv_1, travel two hops north.
  /// Returns the device-side session id the fixes were recorded under.
  Future<String> travelThenDie() async {
    final l = life();
    l.location.nextFix = _fix('open', lat: 23.24, lng: 87.86, at: t0);
    await l.tracking.startDay();
    await _settle();
    final String sid = l.tracking.activeSession!.id;
    l.location.emitFix(_fix('f1',
        lat: 23.25, lng: 87.86, at: t0.add(const Duration(minutes: 2)), session: sid));
    l.location.emitFix(_fix('f2',
        lat: 23.26, lng: 87.86, at: t0.add(const Duration(minutes: 4)), session: sid));
    await _settle();
    await l.tracking.flushOdometer();
    expect(l.tracking.liveDistanceKm, closeTo(2 * hop, 0.02));
    // No dispose: a killed process does not get to tidy up.
    return sid;
  }

  test('legs are persisted with the session ids and the anchor', () async {
    final String sid = await travelThenDie();
    final OdometerState saved = store.current!;
    expect(saved.sessionId, sid);
    expect(saved.serverSessionId, 'srv_1');
    expect(saved.baselineKm, 0);
    expect(saved.localKm, closeTo(2 * hop, 0.02));
    expect(saved.anchor!.id, 'f2');
    expect(saved.anchor!.latitude, 23.26);
    expect(saved.anchor!.isMocked, isFalse);
  });

  test('resume restores baseline, local and anchor; the dead-window chord counts',
      () async {
    await travelThenDie();

    // Life 2: the server only heard about the first hop before the kill.
    final l = life();
    l.repo
      ..status = WorkStatus.working
      ..serverDistanceKm = 1.0
      ..sessions = <WorkSession>[_openOnServer('srv_1', 1.0, t0)];
    await l.tracking.load();

    expect(l.tracking.activeSession!.distanceKm, closeTo(2 * hop, 0.02),
        reason: 'max(server 1.0, persisted 2.22)');
    expect(l.tracking.liveDistanceKm, closeTo(2 * hop, 0.02));

    // First fix after the restart, 20 min later and one hop further north:
    // measured from the restored anchor (f2), not opening a fresh chain.
    l.location.emitFix(_fix('g1',
        lat: 23.27, lng: 87.86, at: t0.add(const Duration(minutes: 24)), session: 'srv_1'));
    await _settle();
    expect(l.tracking.liveDistanceKm, closeTo(3 * hop, 0.03));
    expect(l.tracking.activeSession!.distanceKm, closeTo(3 * hop, 0.03));

    await l.tracking.flushOdometer();
    expect(store.current!.totalKm, closeTo(3 * hop, 0.03));
    expect(store.current!.anchor!.id, 'g1');
  });

  test('a server figure ahead of the persisted one wins, without a surplus',
      () async {
    await travelThenDie();
    final l = life();
    l.repo
      ..status = WorkStatus.working
      ..serverDistanceKm = 5.0
      ..sessions = <WorkSession>[_openOnServer('srv_1', 5.0, t0)];
    await l.tracking.load();

    expect(l.tracking.activeSession!.distanceKm, 5.0);
    expect(l.tracking.liveDistanceKm, 5.0);
  });

  test('an impossible chord across the restart re-anchors and counts nothing',
      () async {
    await travelThenDie();
    final l = life();
    l.repo
      ..status = WorkStatus.working
      ..serverDistanceKm = 1.0
      ..sessions = <WorkSession>[_openOnServer('srv_1', 1.0, t0)];
    await l.tracking.load();

    // ~55 km in one minute.
    l.location.emitFix(_fix('far',
        lat: 23.76, lng: 87.86, at: t0.add(const Duration(minutes: 5)), session: 'srv_1'));
    await _settle();
    expect(l.tracking.liveDistanceKm, closeTo(2 * hop, 0.02));

    // And the chain continues from the new fix with the normal rule.
    l.location.emitFix(_fix('next',
        lat: 23.77, lng: 87.86, at: t0.add(const Duration(minutes: 8)), session: 'srv_1'));
    await _settle();
    expect(l.tracking.liveDistanceKm, closeTo(3 * hop, 0.03));
  });

  test('state for a different session is ignored and cleared', () async {
    store = InMemoryOdometerStore(OdometerState(
      sessionId: 'ses_old',
      serverSessionId: 'srv_old',
      baselineKm: 0,
      localKm: 9.0,
      anchor: _fix('x', lat: 23.30, lng: 87.86, at: t0),
    ));
    final l = life();
    l.repo
      ..status = WorkStatus.working
      ..serverDistanceKm = 1.5
      ..sessions = <WorkSession>[_openOnServer('srv_9', 1.5, t0)];
    await l.tracking.load();
    await l.tracking.flushOdometer();

    expect(l.tracking.liveDistanceKm, 1.5);
    expect(store.current, isNull);

    // No restored anchor: the first fix opens a fresh chain.
    l.location.emitFix(_fix('g1',
        lat: 23.25, lng: 87.86, at: t0.add(const Duration(minutes: 30)), session: 'srv_9'));
    await _settle();
    expect(l.tracking.liveDistanceKm, 1.5);
  });

  test('no double count after resume plus draining the restored queue',
      () async {
    final String clientId = await travelThenDie();
    final l = life();
    l.repo
      ..status = WorkStatus.working
      ..serverDistanceKm = 1.0
      ..sessions = <WorkSession>[_openOnServer('srv_1', 1.0, t0)];
    await l.tracking.load();
    expect(l.tracking.liveDistanceKm, closeTo(2 * hop, 0.02));

    // The location service restores f2 from disk and drains it under the
    // device id it was recorded with. It must reach srv_1, carry the
    // persisted odometer, and add nothing to the device figure.
    await Future<void>.delayed(const Duration(milliseconds: 5));
    final UploadOutcome outcome = await l.tracking.uploadQueuedFixes(
      clientId,
      <LocationLog>[
        _fix('f2',
            lat: 23.26, lng: 87.86, at: t0.add(const Duration(minutes: 4)), session: clientId),
      ],
    );
    expect(outcome.settled, <String>{'f2'});
    expect(l.server.pushedSessionIds.single, 'srv_1');
    expect(l.server.pushedOdometers.single, closeTo(2 * hop, 0.02));
    expect(l.tracking.liveDistanceKm, closeTo(2 * hop, 0.02));

    // The server adopts the client figure (v4 headline max(client, verified));
    // a refresh after that upload retires the resume surplus instead of
    // stacking it on top of the server's now-matching number.
    l.location.emitSync(SyncSnapshot(
        queued: 0, failed: 0, lastSyncedAt: DateTime.now(), isOnline: true));
    await _settle();
    l.repo.serverDistanceKm = 2 * hop;
    await l.tracking.refresh();
    expect(l.tracking.liveDistanceKm, closeTo(2 * hop, 0.02));

    // And a server-verified figure above the device's raises it, once.
    l.repo.serverDistanceKm = 3.0;
    await l.tracking.refresh();
    expect(l.tracking.liveDistanceKm, 3.0);
  });

  test('cleared on session close', () async {
    final l = life();
    l.location.nextFix = _fix('open', lat: 23.24, lng: 87.86, at: t0);
    await l.tracking.startDay();
    await _settle();
    l.location.emitFix(_fix('f1',
        lat: 23.25, lng: 87.86, at: t0.add(const Duration(minutes: 2)),
        session: l.tracking.activeSession!.id));
    await _settle();
    await l.tracking.flushOdometer();
    expect(store.current, isNotNull);

    await l.tracking.pauseSession();
    await l.tracking.flushOdometer();
    expect(store.current, isNull);
  });

  test('cleared on sign-out, and nothing is written after it', () async {
    final String sid = await travelThenDie();
    final TrackingController tracking = controllers.single;
    expect(store.current, isNotNull);

    await tracking.forgetOdometerOnSignOut();
    expect(store.current, isNull);

    locations.single.emitFix(_fix('f3',
        lat: 23.27, lng: 87.86, at: t0.add(const Duration(minutes: 6)), session: sid));
    await _settle();
    await tracking.flushOdometer();
    expect(store.current, isNull);
  });

  test('cleared on account deletion and on day reset', () async {
    await travelThenDie();
    await controllers.single.terminateDeletedAccount();
    expect(store.current, isNull);

    final String sid2 = await travelThenDie();
    expect(sid2, isNotEmpty);
    expect(store.current, isNotNull);
    await controllers.last.resetDay();
    expect(store.current, isNull);
  });

  test('a load with no open session on the server clears stale state',
      () async {
    await travelThenDie();
    final l = life();
    l.repo.status = WorkStatus.notStarted;
    await l.tracking.load();
    await l.tracking.flushOdometer();
    expect(store.current, isNull);
  });
}
