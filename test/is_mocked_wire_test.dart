import 'dart:convert';

import 'package:employeetracking_mobile_app/data/api/api_client.dart';
import 'package:employeetracking_mobile_app/data/api/token_store.dart';
import 'package:employeetracking_mobile_app/data/api/wire.dart';
import 'package:employeetracking_mobile_app/data/models/models.dart';
import 'package:employeetracking_mobile_app/data/repositories/tracking_repository.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// §3.11 `isMocked`: tuple slot 7 (with slot 6 heading always present ahead of
/// it), object key `isMocked`, and the additive `mockedFixCount` on sessions.

LocationLog _fix(String id, {bool isMocked = false, double? heading}) =>
    LocationLog(
      id: id,
      sessionId: 'ses_1',
      latitude: 23.24,
      longitude: 87.86,
      accuracy: 8,
      speedKmh: 12,
      recordedAt: DateTime.utc(2026, 12, 4, 10),
      syncState: SyncState.queued,
      isMocked: isMocked,
      headingDeg: heading,
    );

Map<String, dynamic> _sessionJson({int? mockedFixCount}) => <String, dynamic>{
      'id': 'srv_1',
      'index': 1,
      'startTime': '2026-12-04T10:00:00Z',
      'endTime': null,
      'distanceKm': 1.5,
      'locationPoints': 3,
      'startLatitude': 23.24,
      'startLongitude': 87.86,
      if (mockedFixCount != null) 'mockedFixCount': mockedFixCount,
    };

void main() {
  late List<http.Request> sent;
  late HttpTrackingRepository repo;

  setUp(() async {
    TestWidgetsFlutterBinding.ensureInitialized();
    SharedPreferences.setMockInitialValues(<String, Object>{});
    sent = <http.Request>[];
    final MockClient client = MockClient((http.Request req) async {
      sent.add(req);
      final Object data = req.url.path.endsWith('/tracking/locations')
          ? <String, dynamic>{'accepted': <String>['a', 'm'], 'rejected': <Object>[]}
          : _sessionJson(mockedFixCount: 2);
      return http.Response(
        jsonEncode(<String, dynamic>{'data': data}),
        200,
        headers: <String, String>{'content-type': 'application/json'},
      );
    });
    repo = HttpTrackingRepository(
      ApiClient(tokens: await TokenStore.open(), client: client),
    );
  });

  test('tuple carries heading at slot 6 and isMocked at slot 7', () async {
    await repo.pushLocations(
      sessionId: 'srv_1',
      fixes: <LocationLog>[_fix('a'), _fix('m', isMocked: true, heading: 90)],
    );

    final Map<String, dynamic> body =
        jsonDecode(sent.single.body) as Map<String, dynamic>;
    final List<dynamic> fixes = body['fixes'] as List<dynamic>;

    final List<dynamic> real = fixes[0] as List<dynamic>;
    expect(real, hasLength(8));
    expect(real[5], 'a');
    expect(real[6], isNull, reason: 'unknown heading is null, never 0');
    expect(real[7], isFalse);

    final List<dynamic> mocked = fixes[1] as List<dynamic>;
    expect(mocked[6], 90);
    expect(mocked[7], isTrue);
  });

  test('an out-of-range heading goes as null, keeping slot 7 addressable', () {
    expect(repo.fixTuple(_fix('x', heading: -1))[6], isNull);
    expect(repo.fixTuple(_fix('x', heading: double.nan))[6], isNull);
    expect(repo.fixTuple(_fix('x', heading: 360))[6], isNull);
    expect(repo.fixTuple(_fix('x', heading: 0))[6], 0);
  });

  test('session open/close fix objects carry isMocked', () async {
    await repo.openSession(
        clientId: 'ses_1', fix: _fix('o', isMocked: true));
    await repo.closeSession(
      sessionId: 'srv_1',
      reason: SessionEndReason.pause,
      fix: _fix('c'),
    );

    final Map<String, dynamic> open =
        (jsonDecode(sent[0].body) as Map<String, dynamic>)['fix']
            as Map<String, dynamic>;
    final Map<String, dynamic> close =
        (jsonDecode(sent[1].body) as Map<String, dynamic>)['fix']
            as Map<String, dynamic>;

    expect(open['isMocked'], isTrue);
    expect(close['isMocked'], isFalse);
    expect(open.containsKey('headingDeg'), isTrue);
    expect(open['headingDeg'], isNull);
  });

  test('mockedFixCount parses from the session response', () async {
    final WorkSession s =
        await repo.openSession(clientId: 'ses_1', fix: _fix('o'));
    expect(s.mockedFixCount, 2);
  });

  test('mockedFixCount defaults to 0 when an older server omits it', () {
    expect(Wire.session(_sessionJson()).mockedFixCount, 0);
    expect(Wire.session(_sessionJson(mockedFixCount: 7)).mockedFixCount, 7);
  });

  group('GET /routes read tuple slot 7 isMocked', () {
    RouteTrack parse(List<dynamic> points) => Wire.routeTrack(<String, dynamic>{
          'employeeId': 'e1',
          'date': '2026-12-04',
          'sessions': <dynamic>[_sessionJson()],
          'points': points,
        });

    test('slot 7 true marks the fix fake; false and null do not', () {
      final RouteTrack t = parse(<dynamic>[
        <dynamic>[23.24, 87.86, 1764842400, 8, 12, 1, 90, true],
        <dynamic>[23.25, 87.87, 1764842460, 8, 12, 1, null, false],
        <dynamic>[23.26, 87.88, 1764842520, 8, 12, 1, null, null],
      ]);
      expect(t.points.map((LocationLog p) => p.isMocked).toList(),
          <bool>[true, false, false]);
      expect(t.points.first.headingDeg, 90,
          reason: 'slot 7 must not shift slot 6');
      expect(t.points.first.sessionId, 'srv_1');
    });

    test('an older 6- or 7-slot tuple parses with isMocked false', () {
      final RouteTrack t = parse(<dynamic>[
        <dynamic>[23.24, 87.86, 1764842400, 8, 12, 1],
        <dynamic>[23.25, 87.87, 1764842460, 8, 12, 1, 45.5],
      ]);
      expect(t.points, hasLength(2));
      expect(t.points.every((LocationLog p) => !p.isMocked), isTrue);
      expect(t.points[1].headingDeg, 45.5);
    });

    test('an uncast DB flag (1 / "1") still reads as fake; 0 does not', () {
      final RouteTrack t = parse(<dynamic>[
        <dynamic>[23.24, 87.86, 1764842400, 8, 12, 1, null, 1],
        <dynamic>[23.25, 87.87, 1764842460, 8, 12, 1, null, '1'],
        <dynamic>[23.26, 87.88, 1764842520, 8, 12, 1, null, 0],
        <dynamic>[23.27, 87.89, 1764842580, 8, 12, 1, null, 'false'],
      ]);
      expect(t.points.map((LocationLog p) => p.isMocked).toList(),
          <bool>[true, true, false, false]);
    });
  });
}
