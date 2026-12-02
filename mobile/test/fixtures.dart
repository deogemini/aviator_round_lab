/// A canned non-200 response.
class Reply {
  const Reply(this.status, this.body);

  final int status;
  final Object body;
}

Map<String, Object?> userJson({bool admin = true}) => {'id': 1, 'name': 'Amina', 'email': 'amina@example.test', 'is_admin': admin};

Map<String, Object?> session({bool admin = true}) => {'token': 'new-token', 'token_type': 'Bearer', 'expires_at': null, 'user': userJson(admin: admin)};

/// Canned API responses mirroring the Laravel API's JSON shapes.
Map<String, Object> defaultResponses() => {
      'auth/me': {'data': userJson()},
      'auth/login': session(),
      'auth/register': Reply(201, session()),
      'auth/logout': {'message': 'Signed out.'},
      'settings': {
        'display_timezone': 'Africa/Dar_es_Salaam',
        'lookback_rounds': 200,
        'feed_stale_seconds': 20,
        'available_timezones': ['Africa/Dar_es_Salaam', 'UTC'],
        'realtime': {'app_key': 'public-key', 'port': 8080, 'scheme': 'ws'},
      },
      'platforms': {
        'data': [
          {
            'key': 'demo',
            'name': 'Demo',
            'mode': 'demo',
            'available': true,
            'availability_label': 'Demo data (simulated, not a real game)',
            'unavailable_reason': null,
            'connection_status': null,
            'rooms': [
              {'stream_id': 1, 'room_key': 'demo-room-1', 'room_label': 'Demo room 1', 'source': 'demo'},
            ],
          },
          {
            'key': 'import',
            'name': 'Imported history',
            'mode': 'import',
            'available': true,
            'availability_label': 'Your imported history (replay, not live)',
            'unavailable_reason': null,
            'connection_status': null,
            'rooms': [],
          },
          {
            'key': 'sportpesa',
            'name': 'SportPesa',
            'mode': null,
            'available': false,
            'availability_label': 'Integration unavailable',
            'unavailable_reason': 'No integration documentation or credentials have been supplied for this operator.',
            'connection_status': null,
            'rooms': [],
          },
        ],
      },
      'imports/rounds': const Reply(201, {
        'data': {'stream_id': 9, 'room_label': 'SportPesa Aviator', 'parsed': 5, 'overlap_skipped': 0, 'added': 5, 'gap_before': false, 'total_rounds': 5},
      }),
      'streams/1/live': liveSnapshot(),
      'streams/1/forecasts': {
        'data': [forecast()],
      },
      'streams/1/performance': performance(),
      'streams/1/observations': {
        'rounds_observed': 10,
        'note': 'Descriptive counts only.',
        'colour_counts': {
          'blue': {'count': 5, 'proportion': 0.5},
          'purple': {'count': 4, 'proportion': 0.4},
          'pink': {'count': 1, 'proportion': 0.1},
        },
        'current_purple_run': 0,
        'current_blue_run': 1,
        'purple_runs': {'length_distribution': {'2': 1}},
        'blue_streaks_within_one_minute': {'3': 0},
        'exact_1x_runs_length_distribution': [],
      },
      'rules': {'data': []},
      'streams/1/rounds': {'data': []},
    };

String isoNow([Duration offset = Duration.zero]) => DateTime.now().toUtc().add(offset).toIso8601String();

Map<String, Object?> round({required String id, String state = 'closed', String? multiplier = '12.40', String? colour = 'pink', int? durationMs = 6200, String? startedAt}) => {
      'id': 1,
      'round_id': id,
      'state': state,
      'current_multiplier': multiplier,
      'final_multiplier': state == 'closed' ? multiplier : null,
      'colour': state == 'closed' ? colour : null,
      'colour_label': state == 'closed' && colour != null ? '${colour[0].toUpperCase()}${colour.substring(1)}' : null,
      'duration_ms': state == 'closed' ? durationMs : null,
      'provider_started_at': startedAt ?? isoNow(const Duration(seconds: -12)),
      'provider_ended_at': state == 'closed' ? isoNow(const Duration(seconds: -5)) : null,
      'received_ended_at': state == 'closed' ? isoNow(const Duration(seconds: -5)) : null,
    };

Map<String, Object?> liveSnapshot({bool flying = false}) => {
      'stream': {'id': 1, 'platform_key': 'demo', 'platform_name': 'Demo', 'room_key': 'demo-room-1', 'room_label': 'Demo room 1', 'source': 'demo'},
      'status': {'code': 'demo_receiving', 'label': 'Demo feed receiving', 'is_live': false, 'is_fresh': true, 'last_received_at': isoNow(const Duration(seconds: -1)), 'stale_after_seconds': 20},
      'server_time': isoNow(),
      'current_round': flying ? round(id: 'demo-0000011', state: 'flying', multiplier: '1.45', startedAt: isoNow(const Duration(seconds: -4))) : round(id: 'demo-0000010'),
      'last_closed_round': round(id: 'demo-0000010'),
      'next_round_estimate': {
        'id': 1,
        'state': 'pending',
        'issued_at': isoNow(const Duration(seconds: -5)),
        'target_round_id': null,
        'duration': {'label': 'Historical flight-duration estimate', 'sample_size': 180, 'insufficient_data': false, 'minimum_sample': 10, 'median_ms': 4000, 'p25_ms': 2000, 'p75_ms': 7500},
        'range': {
          'baseline': {'SHORT': 0.52, 'MEDIUM': 0.39, 'FAR': 0.09},
          'baseline_n': 180,
          'feature': {'SHORT': 0.5, 'MEDIUM': 0.4, 'FAR': 0.1},
          'feature_n': 170,
        },
      },
      'event_timing': {
        'label': 'Estimated time of next event above 7x',
        'state': 'pending',
        'first_at': isoNow(const Duration(seconds: -90)),
        'second_at': isoNow(const Duration(seconds: -30)),
        'predicted_at': isoNow(const Duration(seconds: 30)),
        'baseline_predicted_at': null,
      },
      'pending_forecasts': 1,
      'recent_rounds': [round(id: 'demo-0000010')],
    };

Map<String, Object?> forecast() => {
      'id': 7,
      'rule_code': 'A_PINK',
      'rule_title': 'Rule A — Pink recurs three minutes later',
      'rule_version': 1,
      'variant': null,
      'mode': 'demo',
      'state': 'pending',
      'unscored_reason': null,
      'kind': 'clock_minute',
      'target': {'type': 'colour', 'colour': 'pink'},
      'target_description': 'at least one pink round ends in this minute',
      'window_starts_at': '2026-03-02T06:35:00.000Z',
      'window_ends_at': '2026-03-02T06:36:00.000Z',
      'horizon_rounds': null,
      'issued_at': '2026-03-02T06:32:47.300Z',
      'scored_at': null,
      'trigger_count': 1,
      'rule': {'trigger': 'A pink round ends.', 'target': 'At least one pink round ends in the target minute.', 'window': 'Three minutes later.', 'assumptions': []},
    };

Map<String, Object?> performance() => {
      'source_label': 'Demo statistics (simulated data)',
      'minimum_scored_for_comparison': 30,
      'rules': [
        {
          'code': 'A_PINK',
          'title': 'Rule A — Pink recurs three minutes later',
          'version': 1,
          'enabled': true,
          'disabled_reason': null,
          'trigger': 'A pink round ends.',
          'target': 'At least one pink round ends in the target minute.',
          'window': 'Three minutes later.',
          'assumptions': [],
          'baseline_description': 'Share of all fully observed 1-minute windows containing a pink.',
          'variants': [
            {
              'variant': 'All triggers',
              'triggers': 120,
              'forecasts': 104,
              'hits': 18,
              'misses': 82,
              'unscored': 4,
              'pending': 0,
              'scored': 100,
              'hit_rate': 0.18,
              'baseline_rate': 0.21,
              'baseline_windows': 900,
              'difference_pp': -3.0,
              'verdict': 'Worse than baseline, but within normal random variation',
            },
          ],
        },
      ],
      'duration': {
        'label': 'Historical flight-duration estimate',
        'status': 'ok',
        'note': 'Scored only by absolute error in seconds.',
        'historical_only': {'n': 100, 'mean_absolute_error_seconds': 9.1, 'inside_middle_50_rate': 0.49},
        'same_rounds_comparison': {
          'n': 90,
          'status': 'ok',
          'historical_median': {'n': 90, 'mean_absolute_error_seconds': 9.0, 'inside_middle_50_rate': 0.5},
          'feature_based': {'n': 90, 'mean_absolute_error_seconds': 9.4, 'inside_middle_50_rate': 0.47, 'feature': 'Median after same colour'},
        },
      },
      'event_timing': {
        'label': 'Estimated time of next event above 7x',
        'definition': 'def',
        'baseline_definition': 'base',
        'forecasts': 3,
        'scored': 2,
        'pending': 1,
        'unscored': 0,
        'extrapolation_mae_seconds': 80.1,
        'same_events_comparison': {'n': 2, 'extrapolation_mae_seconds': 80.1, 'median_interval_baseline_mae_seconds': 60.2},
        'status': 'Insufficient data',
      },
      'range': {
        'label': 'Next-round range (SHORT < 2.00x, MEDIUM 2.00x–9.99x, FAR ≥ 10.00x)',
        'n': 100,
        'status': 'ok',
        'baseline_description': 'freq',
        'feature_description': 'nb',
        'models': {
          'baseline': {'accuracy': 0.5, 'brier_score': 0.6, 'far_predicted': 0, 'far_correct': 0, 'far_precision': null, 'calibration': []},
          'feature_model': {
            'accuracy': 0.48,
            'brier_score': 0.62,
            'far_predicted': 2,
            'far_correct': 0,
            'far_precision': 0.0,
            'calibration': [
              {'confidence_band': '70%', 'range': '0.65–0.75', 'n': 10, 'mean_confidence': 0.7, 'actual_success_rate': 0.5},
            ],
          },
        },
        'seventy_percent_check': {
          'baseline': null,
          'feature_model': {'confidence_band': '70%', 'range': '0.65–0.75', 'n': 10, 'mean_confidence': 0.7, 'actual_success_rate': 0.5},
        },
      },
      'simulation': null,
    };
