import 'package:employeetracking_mobile_app/services/background_reliability.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  group('OEM guidance', () {
    test('the field team brands each get steps', () {
      for (final String m in <String>[
        'Xiaomi', 'Redmi', 'POCO', 'vivo', 'OPPO', 'realme', 'OnePlus',
        'samsung',
      ]) {
        final OemGuidance? g = oemGuidanceFor(m);
        expect(g, isNotNull, reason: m);
        expect(g!.steps, isNotEmpty, reason: m);
      }
    });

    test('stock-Android brands and unknown input get none', () {
      expect(oemGuidanceFor('Google'), isNull);
      expect(oemGuidanceFor(''), isNull);
      expect(oemGuidanceFor(null), isNull);
    });
  });

  group('Start Day prompt', () {
    late DateTime now;

    AndroidBackgroundReliability build({required bool exempt}) =>
        AndroidBackgroundReliability(
          prefs: SharedPreferences.getInstance(),
          clock: () => now,
          batteryCheck: () async => exempt,
        );

    setUp(() {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      now = DateTime(2026, 12, 3, 9);
    });

    test('never shown when the exemption is already granted', () async {
      expect(await build(exempt: true).shouldPromptOnStartDay(), isFalse);
    });

    test('shown at most once a day while the exemption is missing', () async {
      final AndroidBackgroundReliability r = build(exempt: false);
      expect(await r.shouldPromptOnStartDay(), isTrue);

      await r.markPrompted();
      expect(await r.shouldPromptOnStartDay(), isFalse);

      now = DateTime(2026, 12, 4, 9);
      expect(await r.shouldPromptOnStartDay(), isTrue);
    });
  });
}
