import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart' hide Ref;

import '../../core/providers.dart';
import '../../core/utils/format.dart';
import '../../core/utils/json.dart';
import '../authentication/application/session_controller.dart';
import '../authentication/data/auth_models.dart';
import '../customers/data/customer_repository.dart';

/// The route the representative said they are working today. It is kept on the phone only and
/// narrows the customer list while billing; the server does not know about it.
class TodayRoute {
  const TodayRoute({required this.date, this.id, this.name});

  /// Business date of the choice, `yyyy-MM-dd`.
  final String date;

  /// Null when "All routes" was chosen.
  final String? id;
  final String? name;

  bool get isToday => date == todayColombo();

  String get label => name ?? 'All routes';
}

const _key = 'today_route';

/// The last saved choice. Check [TodayRoute.isToday] before using it.
final todayRouteProvider = FutureProvider<TodayRoute?>((ref) async {
  // Signing in as someone else must not keep the previous choice.
  ref.watch(sessionProvider.select((s) => s.user?.id));
  final raw = await ref.watch(snapshotStoreProvider).readKv(_key);
  final json = raw == null ? null : asMap(jsonDecode(raw));
  if (json == null) return null;
  return TodayRoute(date: asString(json['date']) ?? '', id: asString(json['id']), name: asString(json['name']));
});

bool _asking = false;

/// Asks for today's route when none was chosen today, or always when [change] is set.
/// Does nothing for users who cannot bill, or when no route can be listed.
Future<void> askTodayRoute(BuildContext context, WidgetRef ref, {bool change = false}) async {
  if (_asking || !ref.read(sessionProvider).can(Perm.invoicesCreate)) return;
  _asking = true;
  try {
    final saved = await ref.read(todayRouteProvider.future);
    if (!change && saved != null && saved.isToday) return;

    final routes = await ref.read(customerRepositoryProvider).salesRoutes();
    if (routes.isEmpty || !context.mounted) return;

    final picked = await showDialog<TodayRoute>(
      context: context,
      barrierDismissible: change,
      builder: (context) => PopScope(
        canPop: change,
        child: SimpleDialog(
          title: const Text('Which route today?'),
          children: [
            for (final Ref r in routes)
              SimpleDialogOption(
                onPressed: () => Navigator.pop(context, TodayRoute(date: todayColombo(), id: r.id, name: r.name)),
                child: Text(r.name ?? r.id),
              ),
            SimpleDialogOption(
              onPressed: () => Navigator.pop(context, TodayRoute(date: todayColombo())),
              child: const Text('All routes'),
            ),
          ],
        ),
      ),
    );
    if (picked == null || !context.mounted) return;

    await ref
        .read(snapshotStoreProvider)
        .writeKv(_key, jsonEncode({'date': picked.date, 'id': picked.id, 'name': picked.name}));
    ref.invalidate(todayRouteProvider);
  } catch (_) {
    // No route list (first start without a connection): billing stays on all customers.
  } finally {
    _asking = false;
  }
}
