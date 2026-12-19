import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../../core/providers.dart';
import '../domain/matched_route.dart';

const _cacheKey = 'gps.matched_route_cache';

/// Today's road-matched route of the signed-in representative, from the server.
/// The last good answer for the day is kept on the phone, so the route still shows offline.
/// Returns null when nothing is available: the map then shows the raw recorded points only.
/// Matching never blocks tracking or uploading.
final matchedRouteProvider = FutureProvider.autoDispose.family<MatchedRoute?, String>((ref, date) async {
  try {
    final data = await ref.watch(apiClientProvider).getData('gps/my-route', query: {'date': date});
    final json = (data as Map<String, dynamic>)['matched_route'] as Map<String, dynamic>;
    final route = MatchedRoute.fromJson(json);
    try {
      (await SharedPreferences.getInstance()).setString(_cacheKey, jsonEncode({'date': date, 'route': json}));
    } catch (_) {}
    return route;
  } catch (_) {
    try {
      final raw = (await SharedPreferences.getInstance()).getString(_cacheKey);
      if (raw == null) return null;
      final cached = jsonDecode(raw) as Map<String, dynamic>;
      return cached['date'] == date ? MatchedRoute.fromJson(cached['route'] as Map<String, dynamic>) : null;
    } catch (_) {
      return null;
    }
  }
});
