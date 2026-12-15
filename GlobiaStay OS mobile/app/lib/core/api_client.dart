import 'package:dio/dio.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'config.dart';

/// GlobiaStay OS — the HTTP client.
///
/// Wraps dio with:
///  - a secure token store (Android Keystore / iOS Keychain),
///  - a request interceptor that attaches `Authorization: Bearer <access>`,
///  - a 401 response interceptor that transparently refreshes the access token
///    using the stored refresh token, then retries the original request once.
class ApiClient {
  ApiClient._();
  static final ApiClient instance = ApiClient._();

  final _storage = const FlutterSecureStorage();
  static const _kAccess = 'gs_access_token';
  static const _kRefresh = 'gs_refresh_token';

  late final Dio _dio = _build();

  Dio _build() {
    final dio = Dio(BaseOptions(
      baseUrl: '${AppConfig.apiBaseUrl}${AppConfig.apiPrefix}',
      connectTimeout: const Duration(seconds: 20),
      receiveTimeout: const Duration(seconds: 30),
      // Treat any status as a normal response so we can read the JSON error body.
      validateStatus: (_) => true,
      headers: {
        'Accept': 'application/json',
        if (AppConfig.apiKey.isNotEmpty) 'X-Api-Key': AppConfig.apiKey,
      },
    ));

    dio.interceptors.add(InterceptorsWrapper(
      onRequest: (options, handler) async {
        final token = await _storage.read(key: _kAccess);
        if (token != null && token.isNotEmpty) {
          options.headers['Authorization'] = 'Bearer $token';
        }
        handler.next(options);
      },
      onResponse: (response, handler) async {
        // On a 401 (expired access), try one refresh + replay — unless this IS
        // an auth call (avoid loops).
        final path = response.requestOptions.path;
        final isAuthCall = path.contains('/auth/');
        if (response.statusCode == 401 && !isAuthCall) {
          final refreshed = await _refresh();
          if (refreshed) {
            final retried = await _replay(response.requestOptions);
            return handler.resolve(retried);
          }
        }
        handler.next(response);
      },
    ));
    return dio;
  }

  // ---- token store ----
  Future<void> saveTokens(String access, String refresh) async {
    await _storage.write(key: _kAccess, value: access);
    await _storage.write(key: _kRefresh, value: refresh);
  }

  Future<void> clearTokens() async {
    await _storage.delete(key: _kAccess);
    await _storage.delete(key: _kRefresh);
  }

  Future<bool> hasSession() async {
    final r = await _storage.read(key: _kRefresh);
    return r != null && r.isNotEmpty;
  }

  // ---- refresh ----
  Future<bool> _refresh() async {
    final refresh = await _storage.read(key: _kRefresh);
    if (refresh == null || refresh.isEmpty) return false;
    try {
      final r = await Dio(BaseOptions(
        baseUrl: '${AppConfig.apiBaseUrl}${AppConfig.apiPrefix}',
        validateStatus: (_) => true,
        headers: {'Accept': 'application/json'},
      )).post('/auth/refresh', data: {'refresh_token': refresh});
      if (r.statusCode == 200 && (r.data?['status'] == true)) {
        final d = r.data['data'] as Map;
        await saveTokens(d['access_token'] as String, d['refresh_token'] as String);
        return true;
      }
    } catch (_) {}
    await clearTokens();
    return false;
  }

  Future<Response> _replay(RequestOptions o) async {
    final token = await _storage.read(key: _kAccess);
    return _dio.request(
      o.path,
      data: o.data,
      queryParameters: o.queryParameters,
      options: Options(
        method: o.method,
        headers: {...o.headers, if (token != null) 'Authorization': 'Bearer $token'},
      ),
    );
  }

  // ---- verbs ----
  Future<Response> get(String path, {Map<String, dynamic>? query}) =>
      _dio.get(path, queryParameters: query);

  Future<Response> post(String path, {Object? body}) => _dio.post(path, data: body);
}
