import 'dart:convert';

import 'package:http/http.dart' as http;

class ApiException implements Exception {
  ApiException(this.message, [this.statusCode]);

  final String message;
  final int? statusCode;

  @override
  String toString() => message;
}

/// Thin JSON client for the Laravel API. Holds no credentials: the app never
/// receives operator secrets or tokens.
class ApiClient {
  ApiClient(this.baseUrl, {http.Client? client}) : _client = client ?? http.Client();

  String baseUrl;
  final http.Client _client;

  Uri _uri(String path, [Map<String, String>? query]) {
    final base = baseUrl.endsWith('/') ? baseUrl.substring(0, baseUrl.length - 1) : baseUrl;
    return Uri.parse('$base/api/v1/$path').replace(queryParameters: query == null || query.isEmpty ? null : query);
  }

  Future<dynamic> get(String path, [Map<String, String>? query]) async {
    return _decode(await _guard(() => _client.get(_uri(path, query), headers: _headers)));
  }

  Future<dynamic> post(String path, [Map<String, dynamic>? body]) async {
    return _decode(await _guard(() => _client.post(_uri(path), headers: _headers, body: jsonEncode(body ?? {}))));
  }

  Future<dynamic> put(String path, Map<String, dynamic> body) async {
    return _decode(await _guard(() => _client.put(_uri(path), headers: _headers, body: jsonEncode(body))));
  }

  static const _headers = {'Accept': 'application/json', 'Content-Type': 'application/json'};

  Future<http.Response> _guard(Future<http.Response> Function() call) async {
    try {
      return await call().timeout(const Duration(seconds: 12));
    } catch (error) {
      throw ApiException('Cannot reach the lab server at $baseUrl. Check Settings → Server address. ($error)');
    }
  }

  dynamic _decode(http.Response response) {
    final body = response.body.isEmpty ? null : jsonDecode(response.body);

    if (response.statusCode >= 400) {
      final message = body is Map && body['message'] is String ? body['message'] as String : 'Request failed (${response.statusCode})';
      throw ApiException(message, response.statusCode);
    }

    return body;
  }
}
