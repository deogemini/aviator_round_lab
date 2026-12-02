import 'dart:async';
import 'dart:convert';

import 'package:web_socket_channel/web_socket_channel.dart';

class StreamEvent {
  StreamEvent(this.kind, this.data);

  final String kind;
  final Map<String, dynamic> data;
}

/// Returns the "auth" signature for a private channel, obtained from the lab API with the user's token.
typedef ChannelAuthorizer = Future<String> Function(String socketId, String channel);

/// Minimal Pusher-protocol client for Laravel Reverb private channels.
/// The app key is public by design; the channel signature comes from the authenticated API.
class RealtimeClient {
  RealtimeClient({required this.host, required this.port, required this.appKey, required this.authorize, this.scheme = 'ws'});

  final String host;
  final int port;
  final String appKey;
  final String scheme;
  final ChannelAuthorizer authorize;

  final _events = StreamController<StreamEvent>.broadcast();
  final _connected = StreamController<bool>.broadcast();
  WebSocketChannel? _channel;
  StreamSubscription<dynamic>? _subscription;
  String? _channelName;
  String? _socketId;
  Timer? _reconnect;
  int _attempt = 0;
  bool _closed = false;

  Stream<StreamEvent> get events => _events.stream;
  Stream<bool> get connection => _connected.stream;

  void subscribe(int streamId) {
    final next = 'private-lab.stream.$streamId';

    if (_channelName != null && _channelName != next) {
      _send({'event': 'pusher:unsubscribe', 'data': {'channel': _channelName}});
    }

    _channelName = next;

    if (_channel == null) {
      _connect();
    } else if (_socketId != null) {
      _subscribeCurrent();
    }
  }

  void _connect() {
    if (_closed) {
      return;
    }

    final uri = Uri.parse('$scheme://$host:$port/app/$appKey?protocol=7&client=dart&version=1.0');

    try {
      _channel = WebSocketChannel.connect(uri);
    } catch (_) {
      _scheduleReconnect();
      return;
    }

    // A refused connection completes `ready` with an error; handle it here instead of leaving it unhandled.
    _channel!.ready.catchError((_) {});
    _subscription = _channel!.stream.listen(_onMessage, onError: (_) => _scheduleReconnect(), onDone: _scheduleReconnect);
  }

  Future<void> _subscribeCurrent() async {
    final channel = _channelName;
    final socketId = _socketId;
    if (channel == null || socketId == null) {
      return;
    }

    try {
      final auth = await authorize(socketId, channel);
      _send({'event': 'pusher:subscribe', 'data': {'channel': channel, 'auth': auth}});
    } catch (_) {
      _connected.add(false);
    }
  }

  void _onMessage(dynamic raw) {
    final message = jsonDecode(raw as String) as Map<String, dynamic>;
    final event = message['event'] as String?;

    switch (event) {
      case 'pusher:connection_established':
        _attempt = 0;
        final data = message['data'];
        final decoded = data is String ? jsonDecode(data) as Map<String, dynamic> : data as Map<String, dynamic>;
        _socketId = decoded['socket_id'] as String?;
        _subscribeCurrent();
      case 'pusher_internal:subscription_succeeded':
        _connected.add(true);
      case 'pusher:ping':
        _send({'event': 'pusher:pong', 'data': {}});
      case 'stream.updated':
        final data = message['data'];
        final decoded = data is String ? jsonDecode(data) as Map<String, dynamic> : data as Map<String, dynamic>;
        _events.add(StreamEvent(decoded['kind'] as String, (decoded['data'] as Map?)?.cast<String, dynamic>() ?? {}));
    }
  }

  void _send(Map<String, dynamic> payload) {
    try {
      _channel?.sink.add(jsonEncode(payload));
    } catch (_) {}
  }

  void _scheduleReconnect() {
    if (!_connected.isClosed) {
      _connected.add(false);
    }
    _subscription?.cancel();
    _channel = null;
    _socketId = null;

    if (_closed || _reconnect?.isActive == true) {
      return;
    }

    _attempt = (_attempt + 1).clamp(1, 6);
    _reconnect = Timer(Duration(seconds: 1 << _attempt), _connect);
  }

  void close() {
    _closed = true;
    _reconnect?.cancel();
    _subscription?.cancel();
    _channel?.sink.close();
    _events.close();
    _connected.close();
  }
}
