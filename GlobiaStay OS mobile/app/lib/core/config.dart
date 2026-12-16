/// GlobiaStay OS — app configuration.
///
/// apiBaseUrl points at the GoGlobia backend. For the Android emulator, the
/// host machine is reachable at 10.0.2.2; on a real Sunmi V2 / phone this is
/// the hotel's deployment URL. Override per build with --dart-define.
class AppConfig {
  static const String apiBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://10.0.2.2/goglobia',
  );

  static const String apiPrefix = '/api/supplier';

  /// Optional static site API key (settings.app_settings.api_key). The supplier
  /// endpoints are JWT-gated and exempt from the key, but we send it when set so
  /// the app also works behind a key-enforcing deployment.
  static const String apiKey = String.fromEnvironment('API_KEY', defaultValue: '');

  static const appName = 'GlobiaStay OS';
  static const tagline = 'One Platform. Every Property. Total Control.';
}
