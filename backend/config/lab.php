<?php

return [

    'display_timezone' => env('LAB_DISPLAY_TIMEZONE', 'Africa/Dar_es_Salaam'),

    /*
    | When false, only the very first account (which becomes the admin) can register.
    */
    'registration_open' => (bool) env('LAB_REGISTRATION_OPEN', true),

    /*
    | The WebSocket address the mobile app connects to. In production Reverb listens privately on
    | 127.0.0.1:8080 (REVERB_* is how Laravel publishes to it) while the app connects through the
    | web server on 443/https. Leave blank to reuse REVERB_PORT / REVERB_SCHEME (local development).
    */
    'realtime' => [
        'public_port' => env('LAB_WS_PUBLIC_PORT') ?: null,
        'public_scheme' => env('LAB_WS_PUBLIC_SCHEME') ?: null,
    ],

    'demo_seed' => (int) env('LAB_DEMO_SEED', 20261202),

    /*
    | A stream counts as fresh while its newest valid event arrived within this many seconds.
    */
    'feed_stale_seconds' => (int) env('LAB_FEED_STALE_SECONDS', 20),

    /*
    | Two consecutive events further apart than this (provider time) break observation coverage.
    | Feeds must send heartbeats more often than this during idle periods.
    */
    'coverage_gap_seconds' => (int) env('LAB_COVERAGE_GAP_SECONDS', 15),

    /*
    | Coverage must extend this far past a target window before it is scored, so that
    | slightly late events can still arrive.
    */
    'scoring_grace_seconds' => (int) env('LAB_SCORING_GRACE_SECONDS', 10),

    'minimum_duration_sample' => 10,

    'minimum_scored_for_comparison' => 30,

    'defaults' => [
        'lookback_rounds' => 200,
    ],

    'platforms' => [
        'demo' => [
            'name' => 'Demo',
            'mode' => 'demo',
            'rooms' => [
                'demo-room-1' => 'Demo room 1',
                'demo-room-2' => 'Demo room 2',
            ],
        ],
        /*
        | Round history pasted by a user (e.g. from a game's history strip) and CSV replays.
        | Labelled as replay; order-only imports skip clock-based experiments.
        */
        'import' => [
            'name' => 'Imported history',
            'mode' => 'import',
            'rooms' => [],
        ],
        'sportpesa' => [
            'name' => 'SportPesa',
            /*
            | shared_feed: the operator pushes events in the documented Lab event format to
            |   POST /api/feeds/sportpesa/events, signed with SPORTPESA_INGEST_SECRET.
            | account_linked: OAuth authorization-code flow using only operator-documented URLs.
            | Empty: integration unavailable. No endpoints are assumed.
            */
            'mode' => env('SPORTPESA_FEED_MODE') ?: null,
            'ingest_secret' => env('SPORTPESA_INGEST_SECRET') ?: null,
            'oauth' => [
                'authorize_url' => env('SPORTPESA_OAUTH_AUTHORIZE_URL') ?: null,
                'token_url' => env('SPORTPESA_OAUTH_TOKEN_URL') ?: null,
                'client_id' => env('SPORTPESA_OAUTH_CLIENT_ID') ?: null,
                'client_secret' => env('SPORTPESA_OAUTH_CLIENT_SECRET') ?: null,
                'redirect_uri' => env('SPORTPESA_OAUTH_REDIRECT_URI') ?: null,
            ],
            'rooms' => [],
        ],
    ],

    /*
    | Initial rule versions. Changing parameters later always creates a new version.
    */
    'rules' => [
        'A_PURPLE' => ['enabled' => true, 'params' => ['colour' => 'purple', 'minute_offset' => 3]],
        'A_PINK' => ['enabled' => true, 'params' => ['colour' => 'pink', 'minute_offset' => 3]],
        'B_11X' => ['enabled' => true, 'params' => ['trigger_multiplier' => '11.00', 'target_min_multiplier' => '20.00', 'minute_offset' => 3]],
        'C_BLUE_INDICATORS' => ['enabled' => true, 'params' => [
            'trigger_multipliers' => ['1.43', '1.13', '1.29', '1.49', '1.00', '1.11', '1.12', '1.42'],
            'target_min_multiplier' => '50.00',
            'horizon_rounds' => 5,
        ]],

        'H_PINK_02_03' => ['enabled' => true, 'params' => ['start_minute' => 2, 'end_minute' => 3, 'timezone' => 'Africa/Dar_es_Salaam']],
        'H_PINK_08_09' => ['enabled' => true, 'params' => ['start_minute' => 8, 'end_minute' => 9, 'timezone' => 'Africa/Dar_es_Salaam']],
        'H_PINK_20_22' => ['enabled' => true, 'params' => ['start_minute' => 20, 'end_minute' => 22, 'timezone' => 'Africa/Dar_es_Salaam']],
        'H_PINK_28_30' => ['enabled' => true, 'params' => ['start_minute' => 28, 'end_minute' => 30, 'timezone' => 'Africa/Dar_es_Salaam']],
        'H_PINK_38_39' => ['enabled' => true, 'params' => ['start_minute' => 38, 'end_minute' => 39, 'timezone' => 'Africa/Dar_es_Salaam']],
        'H_PINK_55_57' => ['enabled' => true, 'params' => ['start_minute' => 55, 'end_minute' => 57, 'timezone' => 'Africa/Dar_es_Salaam']],
        'H_PINK_41_AFTER_QUIET' => ['enabled' => true, 'params' => ['minute' => 41, 'quiet_start_minute' => 38, 'quiet_end_minute' => 39, 'timezone' => 'Africa/Dar_es_Salaam']],

        'S1_BALANCED_TWO_BLUES' => ['enabled' => true, 'params' => [
            'balance_lookback_rounds' => 6,
            'required_blue' => 3,
            'required_purple' => 3,
            'cooldown_rounds_after_blue' => 5,
        ]],
        'S2_BLUE_STREAK' => ['enabled' => true, 'params' => ['streak_lengths' => [6, 7, 8], 'target_min_multiplier' => '10.00', 'horizon_rounds' => 1]],
        'S3_FIVE_PURPLES' => ['enabled' => true, 'params' => ['streak_length' => 5, 'target_above_multiplier' => '20.00', 'horizon_rounds' => 1]],
        'S4_PPB_5X' => ['enabled' => false, 'params' => ['batch_definition' => null, 'target_positions' => null, 'target_min_multiplier' => '5.00']],
        'S4_PPB_PINK' => ['enabled' => false, 'params' => ['batch_definition' => null, 'target_positions' => null, 'target_min_multiplier' => '10.00']],
        'S5_PURPLE_AFTER_TWO_BLUES' => ['enabled' => true, 'params' => ['anchor_purple_count' => 4]],
        'S5_FALLBACK_ABOVE_4X' => ['enabled' => true, 'params' => ['anchor_purple_count' => 4, 'target_above_multiplier' => '4.00']],
        'S6_FOUR_PURPLES_RATIO' => ['enabled' => true, 'params' => ['anchor_purple_count' => 4, 'horizon_rounds' => 6, 'required_purple' => 3, 'required_blue' => 3]],
        'S7_ONE_X_STREAK' => ['enabled' => false, 'params' => ['min_one_x_count' => null, 'lookback_rounds' => null, 'target_min_multiplier' => null, 'horizon_rounds' => null]],
    ],

    /*
    | Read-only paper simulation. Virtual units only; nothing is ever wagered.
    */
    'simulation' => [
        'starting_balance' => '100.00',
        'cashout_multiplier' => '1.20',
        'steps' => 20,
    ],
];
