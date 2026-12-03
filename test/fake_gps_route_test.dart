import 'package:employeetracking_mobile_app/core/theme/app_theme.dart';
import 'package:employeetracking_mobile_app/data/models/models.dart';
import 'package:employeetracking_mobile_app/features/admin/map/route_accuracy.dart';
import 'package:employeetracking_mobile_app/features/admin/map/route_map_page.dart';
import 'package:employeetracking_mobile_app/features/admin/map/route_painter.dart';
import 'package:employeetracking_mobile_app/features/admin/map/route_tile_map.dart';
import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_test/flutter_test.dart';

/// Fake GPS (route tuple slot 7, §3.7/§3.11) stays on the admin route map but
/// is drawn as fake: red, dashed, hollow red rings on each spoofed fix, and it
/// outranks the low-accuracy "rough" treatment. These pin the classification,
/// the tile-map rendering decision and the legend.

final DateTime _day = DateTime(2026, 12, 4);

LocationLog _fix(
  int minute, {
  double accuracy = 10,
  bool mocked = false,
  String session = 's1',
}) =>
    LocationLog(
      id: 'f$session$minute',
      sessionId: session,
      latitude: 23.24 + minute * 0.001,
      longitude: 87.86 + minute * 0.001,
      accuracy: accuracy,
      speedKmh: 12,
      recordedAt: _day.add(Duration(hours: 9, minutes: minute)),
      syncState: SyncState.synced,
      isMocked: mocked,
    );

RouteTrack _track(List<LocationLog> points) => RouteTrack(
      employeeId: 'emp1',
      date: _day,
      points: points,
      sessions: <WorkSession>[
        WorkSession(
          id: 's1',
          index: 1,
          startTime: _day.add(const Duration(hours: 9)),
          endTime: _day.add(const Duration(hours: 18)),
          distanceKm: 10,
          locationPoints: points.length,
          startLatitude: 23.24,
          startLongitude: 87.86,
        ),
      ],
      stops: const <StopRecord>[],
      visits: const <CompanyVisit>[],
      totalDistanceKm: 10,
    );

RouteAccuracy _accuracy(List<LocationLog> points) =>
    RouteAccuracy(track: _track(points), thresholdMetres: 50);

void main() {
  group('run classification', () {
    test('fake, rough and clean stretches come out as separate runs', () {
      final List<LocationLog> seg = <LocationLog>[
        _fix(0),
        _fix(1),
        _fix(2, accuracy: 140), // rough
        _fix(3),
        _fix(4),
        _fix(5, mocked: true), // fake
        _fix(6),
        _fix(7),
      ];
      final List<AccuracyRun> runs = _accuracy(seg).runs(seg);

      expect(
        runs.map((AccuracyRun r) => r.quality).toList(),
        <TraceQuality>[
          TraceQuality.clean,
          TraceQuality.rough,
          TraceQuality.clean,
          TraceQuality.fake,
          TraceQuality.clean,
        ],
      );
      // The fake run reaches into and out of the spoofed fix.
      expect(runs[3].points.map((LocationLog p) => p.id),
          <String>['fs14', 'fs15', 'fs16']);
      // Runs still share their boundary fix: no hole in the line.
      for (int i = 1; i < runs.length; i++) {
        expect(runs[i].points.first, same(runs[i - 1].points.last));
      }
    });

    test('fake takes precedence over rough on the same fix and edge', () {
      final List<LocationLog> seg = <LocationLog>[
        _fix(0),
        _fix(1, accuracy: 200, mocked: true),
        _fix(2, accuracy: 200),
        _fix(3),
      ];
      final RouteAccuracy a = _accuracy(seg);

      expect(a.isRough(seg[1]), isFalse,
          reason: 'a mocked fix is fake, never merely rough');
      expect(a.isFake(seg[1]), isTrue);
      expect(a.roughCount, 1, reason: 'only the real weak fix is rough');
      expect(a.fakeCount, 1);

      final List<AccuracyRun> runs = a.runs(seg);
      expect(runs.map((AccuracyRun r) => r.quality).toList(),
          <TraceQuality>[TraceQuality.fake, TraceQuality.rough]);
      expect(runs.first.rough, isFalse);
      expect(runs.first.fake, isTrue);
    });

    test('a day with no mocked fixes has no fake anything', () {
      final List<LocationLog> seg = <LocationLog>[_fix(0), _fix(1), _fix(2)];
      final RouteAccuracy a = _accuracy(seg);
      expect(a.hasFake, isFalse);
      expect(a.fakeFixes, isEmpty);
      expect(a.runs(seg).single.clean, isTrue);
    });

    test('a single-fix segment is classified by that fix', () {
      final List<LocationLog> seg = <LocationLog>[_fix(0, mocked: true)];
      expect(_accuracy(seg).runs(seg).single.fake, isTrue);
    });
  });

  group('FakeGpsTrail (live team map)', () {
    test('lines cover the fake edges; rings sit only on mocked fixes', () {
      final FakeGpsTrail t = FakeGpsTrail.fromSegments(<List<LocationLog>>[
        <LocationLog>[_fix(0), _fix(1, mocked: true), _fix(2), _fix(3)],
        <LocationLog>[_fix(10, session: 's2'), _fix(11, session: 's2')],
      ]);
      expect(t.isEmpty, isFalse);
      expect(t.lines, hasLength(1));
      expect(t.lines.single, hasLength(3));
      expect(t.fixes, hasLength(1));
      expect(t.fixes.single.latitude, closeTo(23.241, 1e-9));
    });

    test('a clean day yields the shared empty trail', () {
      expect(
        FakeGpsTrail.fromSegments(<List<LocationLog>>[
          <LocationLog>[_fix(0), _fix(1)],
        ]),
        same(FakeGpsTrail.none),
      );
    });
  });

  group('tile map rendering', () {
    test('a fake stretch is red and dashed, a rough one stays dotted', () {
      final List<LocationLog> seg = <LocationLog>[
        _fix(0),
        _fix(1),
        _fix(2, accuracy: 140),
        _fix(3),
        _fix(4, mocked: true),
        _fix(5),
      ];
      final List<Polyline<Object>> lines = rawTracePolylines(
        segments: <List<LocationLog>>[seg],
        accuracy: _accuracy(seg),
        underSnap: false,
      );

      // Edges: 0-1 clean, 1-2 and 2-3 rough, 3-4 and 4-5 fake.
      expect(lines, hasLength(3));
      final Polyline<Object> rough = lines[1];
      final Polyline<Object> fake = lines.last;
      expect(rough.pattern.spacingFactor, isNotNull, reason: 'dotted');
      expect(rough.color, isNot(fakeGpsColor));
      expect(fake.color, fakeGpsColor);
      expect(fake.pattern.segments, <double>[kFakeDash, kFakeGap]);
    });

    test('under a road match the fake stretch does not fade', () {
      final List<LocationLog> seg = <LocationLog>[
        _fix(0),
        _fix(1, mocked: true),
        _fix(2),
      ];
      final List<Polyline<Object>> lines = rawTracePolylines(
        segments: <List<LocationLog>>[seg],
        accuracy: _accuracy(seg),
        underSnap: true,
      );
      expect(lines.single.color, fakeGpsColor);
      expect(lines.single.color.a, 1);
    });

    test('every mocked fix gets a hollow red ring, and nothing else does', () {
      final List<LocationLog> seg = <LocationLog>[
        _fix(0),
        _fix(1, mocked: true),
        _fix(2, mocked: true),
        _fix(3, accuracy: 300),
      ];
      final List<CircleMarker<Object>> rings = fakeFixCircles(
        accuracy: _accuracy(seg),
        plate: Colors.white,
      );
      expect(rings, hasLength(2));
      for (final CircleMarker<Object> r in rings) {
        expect(r.borderColor, fakeGpsColor);
        expect(r.color, Colors.white, reason: 'hollow: plate-filled');
        expect(r.useRadiusInMeter, isFalse);
      }
    });

    testWidgets('the painted fallback uses the same fake hue',
        (WidgetTester tester) async {
      late RouteMapColors light;
      late RouteMapColors dark;
      await tester.pumpWidget(MaterialApp(
        home: Builder(builder: (BuildContext c) {
          light = RouteMapColors.of(c);
          return const SizedBox.shrink();
        }),
      ));
      await tester.pumpWidget(MaterialApp(
        theme: ThemeData(brightness: Brightness.dark),
        home: Builder(builder: (BuildContext c) {
          dark = RouteMapColors.of(c);
          return const SizedBox.shrink();
        }),
      ));
      expect(light.fake, fakeGpsColor);
      expect(dark.fake, fakeGpsColor);
    });
  });

  group('legend', () {
    Future<void> pump(WidgetTester tester, List<LocationLog> points) =>
        tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light(),
            home: Scaffold(
              body: SingleChildScrollView(
                child: RouteMapLegend(accuracy: _accuracy(points)),
              ),
            ),
          ),
        );

    testWidgets('shows "Fake GPS" only when the day has mocked points',
        (WidgetTester tester) async {
      await pump(tester, <LocationLog>[_fix(0), _fix(1, mocked: true)]);
      expect(find.text('Fake GPS'), findsOneWidget);
      expect(find.byKey(const ValueKey<String>('legend-fake-gps')),
          findsOneWidget);
      expect(find.textContaining('never count towards distance or working'),
          findsOneWidget);

      await pump(tester, <LocationLog>[_fix(0), _fix(1)]);
      expect(find.text('Fake GPS'), findsNothing);
      expect(find.textContaining('mock-location'), findsNothing);
      expect(find.text('Rough GPS'), findsOneWidget,
          reason: 'the rest of the legend is unchanged');
    });
  });
}
