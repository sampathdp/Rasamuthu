import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../domain/matched_route.dart';

/// Today's road-matched route of the signed-in representative, from the server.
/// Returns null when it cannot be fetched (offline, endpoint unavailable): the map then shows
/// the raw recorded points only. Matching never blocks tracking or uploading.
final matchedRouteProvider = FutureProvider.autoDispose.family<MatchedRoute?, String>((ref, date) async {
  try {
    final data = await ref.watch(apiClientProvider).getData('gps/my-route', query: {'date': date});
    return MatchedRoute.fromJson((data as Map<String, dynamic>)['matched_route'] as Map<String, dynamic>);
  } catch (_) {
    return null;
  }
});
