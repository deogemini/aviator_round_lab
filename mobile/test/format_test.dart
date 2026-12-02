import 'package:aviator_round_lab/src/format.dart';
import 'package:aviator_round_lab/src/models.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:timezone/data/latest_all.dart' as tzdata;

void main() {
  setUpAll(tzdata.initializeTimeZones);

  test('times are displayed in Africa/Dar_es_Salaam by default', () {
    final fmt = TimeFormatter('Africa/Dar_es_Salaam');
    final utc = DateTime.utc(2026, 3, 2, 6, 32, 47);

    expect(fmt.time(utc), '09:32:47');
    expect(fmt.minute(utc), '09:32');
    expect(fmt.window(DateTime.utc(2026, 3, 2, 6, 35), DateTime.utc(2026, 3, 2, 6, 36)), '09:35:00–09:36:00');
  });

  test('midnight rollover across timezones uses full timestamps', () {
    final fmt = TimeFormatter('Africa/Dar_es_Salaam');
    expect(fmt.dateTime(DateTime.utc(2026, 12, 31, 21, 0, 30)), '2027-01-01 00:00:30');
  });

  test('unknown timezone falls back to UTC', () {
    expect(TimeFormatter('Nowhere/Invalid').time(DateTime.utc(2026, 1, 1, 12)), '12:00:00');
  });

  test('number helpers', () {
    expect(seconds(4000), '4.0 s');
    expect(seconds(null), '—');
    expect(percent(0.215), '21.5%');
    expect(signedPoints(-3), '-3.0 pts');
    expect(signedPoints(2.5), '+2.5 pts');
  });

  test('labels for states and reasons', () {
    expect(stateLabel('unscored'), 'Unscored');
    expect(reasonLabel('coverage_incomplete'), 'Feed coverage incomplete for the window');
    expect(reasonLabel('something_new'), 'something new');
  });

  test('round model exposes colour and duration availability', () {
    final round = RoundInfo({'round_id': 'r', 'state': 'closed', 'final_multiplier': '2.00', 'colour': 'purple', 'duration_ms': null});
    expect(round.isFlying, isFalse);
    expect(round.durationMs, isNull);
    expect(round.colour, 'purple');
  });
}
