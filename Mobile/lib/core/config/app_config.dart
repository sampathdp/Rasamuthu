/// Build-time configuration.
///
/// The backend URL is never hard-coded. Pass it when building or running:
///
///   flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1
///   flutter build apk --debug --dart-define=API_BASE_URL=https://staging.example.lk/api/v1
class AppConfig {
  const AppConfig._();

  /// Base URL of the Laravel API including the `/api/v1` prefix.
  static const String apiBaseUrl = String.fromEnvironment('API_BASE_URL');

  /// Default GPS sampling interval in seconds (overridable in the app settings).
  static const int defaultGpsIntervalSeconds =
      int.fromEnvironment('GPS_INTERVAL_SECONDS', defaultValue: 60);

  /// Longest time between positions requested from the phone. The saving interval is separate.
  /// Android may switch the satellite receiver off between widely spaced requests; without
  /// mobile data it then often gets no position at all.
  static const int gpsRequestSeconds = int.fromEnvironment('GPS_REQUEST_SECONDS', defaultValue: 10);

  /// Distance in metres the phone must move before Android reports a position. 0 because
  /// GpsFilter decides what is movement, and needs a second position after an arrival.
  static const int gpsDistanceFilterMeters =
      int.fromEnvironment('GPS_DISTANCE_FILTER_METERS', defaultValue: 0);

  /// Map tile URL template. The default is OpenStreetMap's public server, which is for light use
  /// only; production builds should point this at a tile provider under contract.
  static const String mapTileUrl =
      String.fromEnvironment('MAP_TILE_URL', defaultValue: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png');

  /// GPS points per sync item. The server accepts up to ERP_SYNC_MAX_GPS_POINTS (500 by default).
  static const int gpsPointsPerUpload = 200;

  static const Duration connectTimeout = Duration(seconds: 15);
  static const Duration receiveTimeout = Duration(seconds: 45);

  static bool get isConfigured => apiBaseUrl.trim().isNotEmpty;

  static bool get usesHttps => apiBaseUrl.startsWith('https://');
}
