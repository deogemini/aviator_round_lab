DateTime? parseTime(dynamic value) => value is String ? DateTime.parse(value).toUtc() : null;

class RoomInfo {
  RoomInfo({required this.streamId, required this.roomKey, required this.roomLabel, required this.source, this.orderOnly = false});

  factory RoomInfo.fromJson(Map<String, dynamic> json) => RoomInfo(
        streamId: json['stream_id'] as int,
        roomKey: json['room_key'] as String,
        roomLabel: json['room_label'] as String,
        source: json['source'] as String,
        orderOnly: json['order_only'] as bool? ?? false,
      );

  final int streamId;
  final String roomKey;
  final String roomLabel;
  final String source;

  /// Imported history with round order but no real times.
  final bool orderOnly;
}

class PlatformInfo {
  PlatformInfo({
    required this.key,
    required this.name,
    required this.mode,
    required this.available,
    required this.availabilityLabel,
    required this.unavailableReason,
    required this.connectionStatus,
    required this.rooms,
  });

  factory PlatformInfo.fromJson(Map<String, dynamic> json) => PlatformInfo(
        key: json['key'] as String,
        name: json['name'] as String,
        mode: json['mode'] as String?,
        available: json['available'] as bool,
        availabilityLabel: json['availability_label'] as String,
        unavailableReason: json['unavailable_reason'] as String?,
        connectionStatus: json['connection_status'] as String?,
        rooms: (json['rooms'] as List).map((r) => RoomInfo.fromJson(r as Map<String, dynamic>)).toList(),
      );

  final String key;
  final String name;
  final String? mode;
  final bool available;
  final String availabilityLabel;
  final String? unavailableReason;
  final String? connectionStatus;
  final List<RoomInfo> rooms;
}

class RoundInfo {
  RoundInfo(this.json);

  final Map<String, dynamic> json;

  String get roundId => json['round_id'] as String;
  String get state => json['state'] as String;
  String? get currentMultiplier => json['current_multiplier'] as String?;
  String? get finalMultiplier => json['final_multiplier'] as String?;
  String? get colour => json['colour'] as String?;
  String? get colourLabel => json['colour_label'] as String?;
  int? get durationMs => json['duration_ms'] as int?;
  int? get sequence => json['sequence'] as int?;

  /// True for imported rounds: the stored time is only a placeholder that keeps them in order.
  bool get timeEstimated => json['time_estimated'] as bool? ?? false;
  DateTime? get startedAt => parseTime(json['provider_started_at']);
  DateTime? get endedAt => parseTime(json['provider_ended_at']);
  DateTime? get receivedEndedAt => parseTime(json['received_ended_at']);
  bool get isFlying => state == 'flying';
}

class StreamStatusInfo {
  StreamStatusInfo(this.json);

  final Map<String, dynamic> json;

  String get code => json['code'] as String;
  String get label => json['label'] as String;
  bool get isLive => json['is_live'] as bool;
  bool get isFresh => json['is_fresh'] as bool;
  DateTime? get lastReceivedAt => parseTime(json['last_received_at']);
  int get staleAfterSeconds => json['stale_after_seconds'] as int;
}

class LiveSnapshot {
  LiveSnapshot(this.json);

  final Map<String, dynamic> json;

  Map<String, dynamic> get stream => json['stream'] as Map<String, dynamic>;
  StreamStatusInfo get status => StreamStatusInfo(json['status'] as Map<String, dynamic>);
  DateTime get serverTime => parseTime(json['server_time'])!;
  RoundInfo? get currentRound => json['current_round'] == null ? null : RoundInfo(json['current_round'] as Map<String, dynamic>);
  RoundInfo? get lastClosedRound => json['last_closed_round'] == null ? null : RoundInfo(json['last_closed_round'] as Map<String, dynamic>);
  Map<String, dynamic>? get estimate => json['next_round_estimate'] as Map<String, dynamic>?;
  Map<String, dynamic>? get eventTiming => json['event_timing'] as Map<String, dynamic>?;
  int get pendingForecasts => json['pending_forecasts'] as int;
  List<RoundInfo> get recentRounds => (json['recent_rounds'] as List).map((r) => RoundInfo(r as Map<String, dynamic>)).toList();
}

class ForecastInfo {
  ForecastInfo(this.json);

  final Map<String, dynamic> json;

  int get id => json['id'] as int;
  String get ruleCode => json['rule_code'] as String;
  String get ruleTitle => json['rule_title'] as String;
  int? get ruleVersion => json['rule_version'] as int?;
  String? get variant => json['variant'] as String?;
  String get state => json['state'] as String;
  String? get unscoredReason => json['unscored_reason'] as String?;
  String get kind => json['kind'] as String;
  String get targetDescription => json['target_description'] as String;
  DateTime? get windowStartsAt => parseTime(json['window_starts_at']);
  DateTime? get windowEndsAt => parseTime(json['window_ends_at']);
  int? get horizonRounds => json['horizon_rounds'] as int?;
  DateTime get issuedAt => parseTime(json['issued_at'])!;
  DateTime? get scoredAt => parseTime(json['scored_at']);
  int? get triggerCount => json['trigger_count'] as int?;
  RoundInfo? get anchorRound => json['anchor_round'] == null ? null : RoundInfo(json['anchor_round'] as Map<String, dynamic>);
  RoundInfo? get matchedRound => json['matched_round'] == null ? null : RoundInfo(json['matched_round'] as Map<String, dynamic>);
  Map<String, dynamic> get rule => json['rule'] as Map<String, dynamic>;
  bool get isClockWindow => kind == 'clock_minute';
}
