import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:url_launcher/url_launcher.dart';

import 'api.dart';
import 'format.dart';
import 'models.dart';
import 'realtime.dart';
import 'token_store.dart';

/// Android emulator reaches the host machine at 10.0.2.2.
const defaultServerAddress = String.fromEnvironment('LAB_API_URL', defaultValue: 'http://10.0.2.2:8000');

class LabUser {
  LabUser(this.json);

  final Map<String, dynamic> json;

  String get name => json['name'] as String;
  String get email => json['email'] as String;
  bool get isAdmin => json['is_admin'] as bool? ?? false;
}

class LabController extends ChangeNotifier {
  LabController({ApiClient? api, TokenStore? tokens, this.enableRealtime = true})
      : api = api ?? ApiClient(defaultServerAddress),
        tokens = tokens ?? SecureTokenStore() {
    this.api.onUnauthorized = _onUnauthorized;
  }

  final ApiClient api;
  final TokenStore tokens;
  final bool enableRealtime;

  SharedPreferences? _prefs;
  RealtimeClient? _realtime;
  StreamSubscription<StreamEvent>? _eventSub;
  StreamSubscription<bool>? _connectionSub;
  Timer? _clock;
  Timer? _poll;
  bool _refreshing = false;
  bool _disposed = false;

  /// False until the stored token (if any) has been checked with the server.
  bool authChecked = false;
  LabUser? user;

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

  bool get isSignedIn => user != null;
  bool get isAdmin => user?.isAdmin ?? false;
  TimeFormatter get fmt => TimeFormatter(timezone);
  String get serverAddress => api.baseUrl;
  DateTime get serverNow => DateTime.now().toUtc().add(serverOffset);

  PlatformInfo? get selectedPlatform => platforms.where((p) => p.key == selectedPlatformKey).firstOrNull;

  Future<void> init() async {
    _prefs = await SharedPreferences.getInstance();
    api.baseUrl = _prefs!.getString('server_address') ?? api.baseUrl;
    _clock = Timer.periodic(const Duration(seconds: 1), (_) => _notify());
    _poll = Timer.periodic(const Duration(seconds: 4), (_) {
      if (isSignedIn && !realtimeConnected && selectedRoom != null) {
        refreshLive();
      }
    });

    try {
      final token = await _readToken();
      if (token != null) {
        api.token = token;
        final me = (await api.get('auth/me')) as Map<String, dynamic>;
        user = LabUser(me['data'] as Map<String, dynamic>);
      }
    } on ApiException catch (e) {
      if (!e.isUnauthorized) {
        error = e.message;
      }
    } finally {
      authChecked = true;
      _notify();
    }

    if (isSignedIn) {
      await _afterSignIn();
    }
  }

  /// A broken or slow keystore must never block the app: treat it as "not signed in".
  Future<String?> _readToken() async {
    try {
      return await tokens.read().timeout(const Duration(seconds: 5));
    } catch (_) {
      return null;
    }
  }

  Future<void> setServerAddress(String address) async {
    api.baseUrl = address.trim();
    await _prefs?.setString('server_address', api.baseUrl);
    _closeRealtime();
    if (isSignedIn) {
      await loadSettings();
      await loadPlatforms();
    }
    _notify();
  }

  /// Throws [ApiException] with field errors on failure.
  Future<void> login(String email, String password) async {
    final response = (await api.post('auth/login', {'email': email, 'password': password, 'device_name': 'Aviator Round Lab app'})) as Map<String, dynamic>;
    await _storeSession(response);
  }

  Future<void> register(String name, String email, String password, String confirmation) async {
    final response = (await api.post('auth/register', {
      'name': name,
      'email': email,
      'password': password,
      'password_confirmation': confirmation,
      'device_name': 'Aviator Round Lab app',
    })) as Map<String, dynamic>;
    await _storeSession(response);
  }

  Future<void> logout() async {
    try {
      await api.post('auth/logout');
    } on ApiException catch (_) {
      // The local session is cleared even if the server cannot be reached.
    }
    await _clearSession();
  }

  Future<void> _storeSession(Map<String, dynamic> response) async {
    api.token = response['token'] as String;
    await tokens.write(api.token!);
    user = LabUser(response['user'] as Map<String, dynamic>);
    error = null;
    _notify();
    await _afterSignIn();
  }

  Future<void> _afterSignIn() async {
    await loadSettings();
    await loadPlatforms();

    final savedStream = _prefs?.getInt('stream_id');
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

  void _onUnauthorized() {
    if (isSignedIn) {
      error = 'Your session has ended. Please sign in again.';
      _clearSession();
    }
  }

  Future<void> _clearSession() async {
    await tokens.clear();
    api.token = null;
    user = null;
    live = null;
    selectedRoom = null;
    selectedPlatformKey = null;
    platforms = [];
    _closeRealtime();
    _notify();
  }

  Future<void> loadSettings() async {
    try {
      settings = (await api.get('settings')) as Map<String, dynamic>;
      timezone = settings!['display_timezone'] as String;
      error = null;
    } on ApiException catch (e) {
      error = e.message;
    }
    _notify();
  }

  Future<void> updateSettings(Map<String, dynamic> changes) async {
    settings = (await api.put('settings', changes)) as Map<String, dynamic>;
    timezone = settings!['display_timezone'] as String;
    _notify();
  }

  Future<void> loadPlatforms() async {
    loading = true;
    _notify();

    try {
      final response = (await api.get('platforms')) as Map<String, dynamic>;
      platforms = (response['data'] as List).map((p) => PlatformInfo.fromJson(p as Map<String, dynamic>)).toList();
      error = null;
    } on ApiException catch (e) {
      error = e.message;
    } finally {
      loading = false;
      _notify();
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

  /// The selected room is imported history: round order is known, times are not.
  bool get selectedOrderOnly => selectedRoom?.orderOnly ?? false;

  /// Imports pasted results (admin only), then opens the imported room.
  Future<Map<String, dynamic>> importRounds({required String label, required String text, required bool newestFirst, required bool continuesPrevious}) async {
    final response = (await api.post('imports/rounds', {
      'label': label,
      'text': text,
      'order': newestFirst ? 'newest_first' : 'oldest_first',
      'continues_previous': continuesPrevious,
    })) as Map<String, dynamic>;
    final result = response['data'] as Map<String, dynamic>;

    await loadPlatforms();
    for (final platform in platforms) {
      for (final room in platform.rooms) {
        if (room.streamId == result['stream_id']) {
          await selectRoom(platform, room);
        }
      }
    }
    dataVersion++;
    _notify();

    return result;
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
    if (room == null || _refreshing || !isSignedIn) {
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
      _notify();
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
      _realtime = RealtimeClient(
        host: host,
        port: realtimeConfig!['port'] as int,
        appKey: key,
        scheme: realtimeConfig['scheme'] as String? ?? 'ws',
        authorize: api.authorizeChannel,
      );
      _eventSub = _realtime!.events.listen(_onEvent);
      _connectionSub = _realtime!.connection.listen((connected) {
        realtimeConnected = connected;
        _notify();
      });
    }

    _realtime!.subscribe(streamId);
  }

  void _closeRealtime() {
    _eventSub?.cancel();
    _connectionSub?.cancel();
    _realtime?.close();
    _realtime = null;
    realtimeConnected = false;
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
        _notify();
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

  void _notify() {
    if (!_disposed) {
      notifyListeners();
    }
  }

  @override
  void dispose() {
    _disposed = true;
    _clock?.cancel();
    _poll?.cancel();
    _closeRealtime();
    super.dispose();
  }
}
