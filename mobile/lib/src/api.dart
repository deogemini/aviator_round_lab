import 'dart:convert';

import 'package:http/http.dart' as http;

class ApiException implements Exception {
  ApiException(this.message, [this.statusCode, this.fieldErrors = const {}]);

  final String message;
  final int? statusCode;

  /// Validation errors by field, e.g. {'email': 'An account with this email already exists.'}.
  final Map<String, String> fieldErrors;

  bool get isUnauthorized => statusCode == 401;

  @override
  String toString() => message;
}

/// JSON client for the Laravel API. Sends the user's bearer token; never holds operator secrets.
class ApiClient {
  ApiClient(this.baseUrl, {http.Client? client}) : _client = client ?? http.Client();

  String baseUrl;
  String? token;

  /// Called when the server rejects the token (expired or revoked).
  void Function()? onUnauthorized;

  final http.Client _client;

  String get _base => baseUrl.endsWith('/') ? baseUrl.substring(0, baseUrl.length - 1) : baseUrl;

  Uri _uri(String path, [Map<String, String>? query]) =>
      Uri.parse('$_base/api/v1/$path').replace(queryParameters: query == null || query.isEmpty ? null : query);

  Map<String, String> get _headers => {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
      };

  Future<dynamic> get(String path, [Map<String, String>? query]) async {
    return _decode(await _guard(() => _client.get(_uri(path, query), headers: _headers)));
  }

  Future<dynamic> post(String path, [Map<String, dynamic>? body]) async {
    return _decode(await _guard(() => _client.post(_uri(path), headers: _headers, body: jsonEncode(body ?? {}))));
  }

  Future<dynamic> put(String path, Map<String, dynamic> body) async {
    return _decode(await _guard(() => _client.put(_uri(path), headers: _headers, body: jsonEncode(body))));
  }

  /// Signs a private WebSocket channel subscription (Pusher protocol) with the bearer token.
  Future<String> authorizeChannel(String socketId, String channel) async {
    final response = await _guard(() => _client.post(
          Uri.parse('$_base/api/broadcasting/auth'),
          headers: _headers,
          body: jsonEncode({'socket_id': socketId, 'channel_name': channel}),
        ));
    return (_decode(response) as Map<String, dynamic>)['auth'] as String;
  }

  Future<http.Response> _guard(Future<http.Response> Function() call) async {
    try {
      return await call().timeout(const Duration(seconds: 12));
    } catch (error) {
      throw ApiException('Cannot reach the lab server at $baseUrl. Check the server address. ($error)');
    }
  }

  dynamic _decode(http.Response response) {
    dynamic body;
    try {
      body = response.body.isEmpty ? null : jsonDecode(response.body);
    } catch (_) {
      body = null;
    }

    if (response.statusCode >= 400) {
      if (response.statusCode == 401) {
        onUnauthorized?.call();
      }

      final fields = <String, String>{};
      if (body is Map && body['errors'] is Map) {
        (body['errors'] as Map).forEach((key, value) {
          if (value is List && value.isNotEmpty) {
            fields[key as String] = value.first.toString();
          }
        });
      }

      final message = response.statusCode == 401
          ? 'Your session has ended. Please sign in again.'
          : (body is Map && body['message'] is String ? body['message'] as String : 'Request failed (${response.statusCode})');
      throw ApiException(message, response.statusCode, fields);
    }

    return body;
  }
}
