import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import 'config.dart';

class ApiException implements Exception {
  ApiException(this.message, {this.code = 'error', this.status = 0});
  final String message;
  final String code;
  final int status;

  bool get isNetwork => code == 'network';
  bool get isAuth => code == 'auth' || code == 'banned';

  @override
  String toString() => message;
}

/// Thin JSON client for api.php.
class Api {
  Api._();
  static final Api instance = Api._();

  final http.Client _client = http.Client();
  String? token;

  Map<String, String> _headers({bool json = true}) => {
        'Accept': 'application/json',
        if (json) 'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
      };

  Uri _uri(String action) => Uri.parse('${AppConfig.apiBase}?action=$action');

  Future<Map<String, dynamic>> post(String action, [Map<String, dynamic>? body]) async {
    try {
      final res = await _client
          .post(_uri(action), headers: _headers(), body: jsonEncode(body ?? const {}))
          .timeout(const Duration(seconds: 75));
      return _decode(res);
    } on SocketException {
      throw ApiException('network', code: 'network');
    } on TimeoutException {
      throw ApiException('network', code: 'network');
    } on http.ClientException {
      throw ApiException('network', code: 'network');
    }
  }

  Future<Map<String, dynamic>> upload(String action, String field, File file) async {
    try {
      final req = http.MultipartRequest('POST', _uri(action))
        ..headers.addAll(_headers(json: false))
        ..files.add(await http.MultipartFile.fromPath(field, file.path));
      final streamed = await _client.send(req).timeout(const Duration(seconds: 120));
      final res = await http.Response.fromStream(streamed);
      return _decode(res);
    } on SocketException {
      throw ApiException('network', code: 'network');
    } on TimeoutException {
      throw ApiException('network', code: 'network');
    } on http.ClientException {
      throw ApiException('network', code: 'network');
    }
  }

  Map<String, dynamic> _decode(http.Response res) {
    Map<String, dynamic> j;
    try {
      j = jsonDecode(utf8.decode(res.bodyBytes)) as Map<String, dynamic>;
    } catch (_) {
      throw ApiException('server', code: 'server_error', status: res.statusCode);
    }
    if (j['ok'] != true) {
      throw ApiException((j['error'] ?? 'Error').toString(),
          code: (j['code'] ?? 'error').toString(), status: res.statusCode);
    }
    return j;
  }
}
