import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:latlong2/latlong.dart';

import 'package:employeetracking_mobile_app/core/config/map_config.dart';
import 'package:employeetracking_mobile_app/data/models/models.dart';
import 'package:employeetracking_mobile_app/services/osrm_service.dart';

LocationLog _fix(int i, double lat, double lng) => LocationLog(
      id: 'p$i',
      sessionId: 's1',
      latitude: lat,
      longitude: lng,
      accuracy: 8,
      speedKmh: 20,
      recordedAt: DateTime.utc(2026, 12, 3, 9, 0, i * 10),
      syncState: SyncState.synced,
    );

void main() {
  // Raw GPS trace is the default: device-side snapping is opt-in with
  // --dart-define=SNAP_TO_ROADS=true. This suite runs without that define.
  test('road snapping is off by default', () {
    expect(MapConfig.snapToRoads, isFalse);
  });

  test('with snapping off, snapTrack returns the raw trace and never calls '
      'the network', () async {
    int calls = 0;
    final OsrmService osrm = OsrmService(
      client: MockClient((http.Request _) async {
        calls++;
        return http.Response('{}', 500);
      }),
    );
    addTearDown(osrm.dispose);

    final List<LocationLog> segment = <LocationLog>[
      _fix(0, 23.2324, 87.8615),
      _fix(1, 23.2330, 87.8622),
      _fix(2, 23.2338, 87.8630),
    ];

    final List<List<LatLng>> out =
        await osrm.snapTrack(<List<LocationLog>>[segment]);

    expect(calls, 0);
    expect(out, hasLength(1));
    expect(
      out.single,
      segment.map((LocationLog p) => LatLng(p.latitude, p.longitude)).toList(),
    );
  });
}
