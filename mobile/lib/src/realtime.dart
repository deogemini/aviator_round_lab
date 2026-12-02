import 'dart:async';
import 'dart:convert';

import 'package:web_socket_channel/web_socket_channel.dart';

class StreamEvent {
  StreamEvent(this.kind, this.data);

  final String kind;
  final Map<String, dynamic> data;
}

/// Minimal Pusher-protocol client for Laravel Reverb public channels.
/// The app key is public by design; no secrets are used on the device.
class RealtimeClient {
  RealtimeClient({required this.host, required this.port, required this.appKey, this.scheme = 'ws'});

  final String host;
  final int port;
  final String appKey;
  final String scheme;

  final _events = StreamController<StreamEvent>.broadcast();
  final _connected = StreamController<bool>.broadcast();
  WebSocketChannel? _channel;
  StreamSubscription<dynamic>? _subscription;
  String? _channelName;
  Timer? _reconnect;
  int _attempt = 0;
  bool _closed = false;

  Stream<StreamEvent> get events => _events.stream;
  Stream<bool> get connection => _connected.stream;

  void subscribe(int streamId) {
    final next = 'lab.stream.$streamId';

    if (_channelName != null && _channelName != next) {
      _send({'event': 'pusher:unsubscribe', 'data': {'channel': _channelName}});
    }

    _channelName = next;

    if (_channel == null) {
      _connect();
    } else {
      _send({'event': 'pusher:subscribe', 'data': {'channel': next}});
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

    _subscription = _channel!.stream.listen(_onMessage, onError: (_) => _scheduleReconnect(), onDone: _scheduleReconnect);
  }

  void _onMessage(dynamic raw) {
    final message = jsonDecode(raw as String) as Map<String, dynamic>;
    final event = message['event'] as String?;

    switch (event) {
      case 'pusher:connection_established':
        _attempt = 0;
        _connected.add(true);
        if (_channelName != null) {
          _send({'event': 'pusher:subscribe', 'data': {'channel': _channelName}});
        }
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
    _connected.add(false);
    _subscription?.cancel();
    _channel = null;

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
