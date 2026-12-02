import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'package:timezone/timezone.dart' as tz;

/// Formats UTC instants in the selected display timezone (default Africa/Dar_es_Salaam).
class TimeFormatter {
  TimeFormatter(this.timezoneName);

  final String timezoneName;

  tz.Location get _location {
    try {
      return tz.getLocation(timezoneName);
    } catch (_) {
      return tz.UTC;
    }
  }

  tz.TZDateTime local(DateTime utc) => tz.TZDateTime.from(utc, _location);

  String time(DateTime? utc, {bool millis = false}) {
    if (utc == null) {
      return '—';
    }
    return DateFormat(millis ? 'HH:mm:ss.SSS' : 'HH:mm:ss').format(local(utc));
  }

  String minute(DateTime? utc) => utc == null ? '—' : DateFormat('HH:mm').format(local(utc));

  String dateTime(DateTime? utc) => utc == null ? '—' : DateFormat('yyyy-MM-dd HH:mm:ss').format(local(utc));

  String abbreviation(DateTime utc) => local(utc).timeZoneName;

  /// "09:35:00–09:36:00" for a clock window.
  String window(DateTime? start, DateTime? end) => '${time(start)}–${time(end)}';
}

String seconds(int? ms, {int digits = 1}) => ms == null ? '—' : '${(ms / 1000).toStringAsFixed(digits)} s';

String percent(num? rate, {int digits = 1}) => rate == null ? '—' : '${(rate * 100).toStringAsFixed(digits)}%';

String signedPoints(num? pp) => pp == null ? '—' : '${pp >= 0 ? '+' : ''}${pp.toStringAsFixed(1)} pts';

Color colourFor(String? colour) => switch (colour) {
      'blue' => const Color(0xFF3B82F6),
      'purple' => const Color(0xFF8B5CF6),
      'pink' => const Color(0xFFEC4899),
      _ => Colors.grey,
    };

Color stateColour(String state) => switch (state) {
      'hit' => const Color(0xFF16A34A),
      'miss' => const Color(0xFFDC2626),
      'unscored' => Colors.grey,
      _ => const Color(0xFFD97706),
    };

String stateLabel(String state) => switch (state) {
      'hit' => 'Hit',
      'miss' => 'Miss',
      'unscored' => 'Unscored',
      'pending' => 'Pending',
      _ => state,
    };

String reasonLabel(String? reason) => switch (reason) {
      null => '',
      'coverage_incomplete' => 'Feed coverage incomplete for the window',
      'issued_after_window_opened' => 'Issued after the window had opened',
      'coverage_gap_in_horizon' => 'Feed gap inside the round horizon',
      'coverage_gap_before_horizon_completed' => 'Feed gap before the horizon completed',
      'next_round_start_not_observed' => 'Next round start not observed',
      'coverage_gap_before_start' => 'Feed gap before the next round started',
      'issue_time_not_before_round_start' => 'Could not verify it was issued before the round started',
      'another_round_between' => 'Could not bind to the next round',
      'feed_gap_before_next_event' => 'Feed gap before the next event',
      _ => reason.replaceAll('_', ' '),
    };
