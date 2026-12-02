import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:url_launcher/url_launcher.dart';

import 'api.dart';
import 'format.dart';
import 'models.dart';
import 'realtime.dart';

/// Android emulator reaches the host machine at 10.0.2.2.
const defaultServerAddress = String.fromEnvironment('LAB_API_URL', defaultValue: 'http://10.0.2.2:8000');

class LabController extends ChangeNotifier {
  LabController({ApiClient? api, this.enableRealtime = true}) : api = api ?? ApiClient(defaultServerAddress);

  final ApiClient api;
  final bool enableRealtime;

  SharedPreferences? _prefs;
  RealtimeClient? _realtime;
  StreamSubscription<StreamEvent>? _eventSub;
  StreamSubscription<bool>? _connectionSub;
  Timer? _clock;
  Timer? _poll;
  bool _refreshing = false;

  String timezone = 'Africa/Dar_es_Salaam';
  Map<String, dynamic>? settings;
  List<PlatformInfo> platforms = [];
  String? selectedPlatformKey;
  RoomInfo? selectedRoom;
  LiveSnapshot? live;
  Duration serverOffset = Duration.zero;
  bool realtimeConnected = false;
  DateTime? lastPushAt;
  String? error;
  bool loading = false;

  /// Bumped whenever forecasts or rounds change so open screens can reload.
  int dataVersion = 0;

  TimeFormatter get fmt => TimeFormatter(timezone);
  String get serverAddress => api.baseUrl;
  DateTime get serverNow => DateTime.now().toUtc().add(serverOffset);

  PlatformInfo? get selectedPlatform => platforms.where((p) => p.key == selectedPlatformKey).firstOrNull;

  Future<void> init() async {
    _prefs = await SharedPreferences.getInstance();
    api.baseUrl = _prefs!.getString('server_address') ?? api.baseUrl;
    _clock = Timer.periodic(const Duration(seconds: 1), (_) => notifyListeners());
    _poll = Timer.periodic(const Duration(seconds: 4), (_) {
      if (!realtimeConnected && selectedRoom != null) {
        refreshLive();
      }
    });
    await loadSettings();
    await loadPlatforms();

    final savedStream = _prefs!.getInt('stream_id');
    if (savedStream != null) {
      for (final platform in platforms) {
        for (final room in platform.rooms) {
          if (room.streamId == savedStream) {
            await selectRoom(platform, room);
          }
        }
      }
    }
  }

  Future<void> setServerAddress(String address) async {
    api.baseUrl = address.trim();
    await _prefs?.setString('server_address', api.baseUrl);
    _realtime?.close();
    _realtime = null;
    await loadSettings();
    await loadPlatforms();
  }

  Future<void> loadSettings() async {
    try {
      settings = (await api.get('settings')) as Map<String, dynamic>;
      timezone = settings!['display_timezone'] as String;
      error = null;
    } on ApiException catch (e) {
      error = e.message;
    }
    notifyListeners();
  }

  Future<void> updateSettings(Map<String, dynamic> changes) async {
    settings = (await api.put('settings', changes)) as Map<String, dynamic>;
    timezone = settings!['display_timezone'] as String;
    notifyListeners();
  }

  Future<void> loadPlatforms() async {
    loading = true;
    notifyListeners();

    try {
      final response = (await api.get('platforms')) as Map<String, dynamic>;
      platforms = (response['data'] as List).map((p) => PlatformInfo.fromJson(p as Map<String, dynamic>)).toList();
      error = null;
    } on ApiException catch (e) {
      error = e.message;
    } finally {
      loading = false;
      notifyListeners();
    }
  }

  Future<void> selectRoom(PlatformInfo platform, RoomInfo room) async {
    selectedPlatformKey = platform.key;
    selectedRoom = room;
    live = null;
    await _prefs?.setInt('stream_id', room.streamId);
    _subscribe(room.streamId);
    await refreshLive();
  }

  /// Opens the operator's own sign-in page in the system browser (passwords/OTPs never touch the app).
  Future<String> connectPlatform(PlatformInfo platform) async {
    final response = (await api.post('platforms/${platform.key}/connect')) as Map<String, dynamic>;
    final url = Uri.parse(response['authorize_url'] as String);
    await launchUrl(url, mode: LaunchMode.externalApplication);
    return response['message'] as String;
  }

  Future<void> refreshLive() async {
    final room = selectedRoom;
    if (room == null || _refreshing) {
      return;
    }

    _refreshing = true;
    try {
      final json = (await api.get('streams/${room.streamId}/live')) as Map<String, dynamic>;
      if (selectedRoom?.streamId == room.streamId) {
        live = LiveSnapshot(json);
        serverOffset = live!.serverTime.difference(DateTime.now().toUtc());
        error = null;
      }
    } on ApiException catch (e) {
      error = e.message;
    } finally {
      _refreshing = false;
      notifyListeners();
    }
  }

  void _subscribe(int streamId) {
    if (!enableRealtime) {
      return;
    }

    final realtimeConfig = settings?['realtime'] as Map<String, dynamic>?;
    final key = realtimeConfig?['app_key'] as String?;
    if (key == null || key.isEmpty) {
      return;
    }

    if (_realtime == null) {
      final host = Uri.parse(api.baseUrl).host;
      _realtime = RealtimeClient(host: host, port: realtimeConfig!['port'] as int, appKey: key, scheme: realtimeConfig['scheme'] as String? ?? 'ws');
      _eventSub = _realtime!.events.listen(_onEvent);
      _connectionSub = _realtime!.connection.listen((connected) {
        realtimeConnected = connected;
        notifyListeners();
      });
    }

    _realtime!.subscribe(streamId);
  }

  void _onEvent(StreamEvent event) {
    lastPushAt = DateTime.now().toUtc();

    if (event.kind == 'round_tick' && live != null) {
      final current = live!.json['current_round'] as Map<String, dynamic>?;
      if (current != null && current['round_id'] == event.data['round_id']) {
        current['current_multiplier'] = event.data['multiplier'];
        current['state'] = 'flying';
        current['last_tick_at'] = event.data['provider_at'];
        (live!.json['status'] as Map<String, dynamic>)['last_received_at'] = event.data['provider_at'];
        notifyListeners();
        return;
      }
    }

    if (event.kind == 'round_ended' || event.kind == 'round_started') {
      dataVersion++;
    }

    refreshLive();
  }

  /// Seconds since the newest valid event for this room, using server-corrected time.
  int? get secondsSinceLastEvent {
    final last = live?.status.lastReceivedAt;
    return last == null ? null : serverNow.difference(last).inSeconds;
  }

  /// "Live" only when the server reports a live, available integration AND events are still fresh.
  bool get showLive {
    final status = live?.status;
    final age = secondsSinceLastEvent;
    return status != null && status.isLive && age != null && age <= status.staleAfterSeconds;
  }

  String get statusLabel {
    final status = live?.status;
    if (status == null) {
      return selectedRoom == null ? 'No room selected' : 'Connecting…';
    }
    if (status.isLive && !showLive) {
      return 'Not live — no fresh events';
    }
    if (status.code == 'demo_receiving' && (secondsSinceLastEvent ?? 999) > status.staleAfterSeconds) {
      return 'Demo feed stopped or stale';
    }
    return status.label;
  }

  @override
  void dispose() {
    _clock?.cancel();
    _poll?.cancel();
    _eventSub?.cancel();
    _connectionSub?.cancel();
    _realtime?.close();
    super.dispose();
  }
}
