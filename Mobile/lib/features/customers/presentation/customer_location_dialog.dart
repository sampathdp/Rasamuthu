import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../../core/sync/sync_coordinator.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../../location/application/tracking_controller.dart';
import '../../location/data/location_platform.dart';
import '../data/customer_models.dart';

/// Asks to save the shop's position when a customer without one is billed. Skipping is allowed,
/// so billing is never blocked by a weak GPS signal.
Future<void> askForCustomerLocation(BuildContext context, WidgetRef ref, Customer customer) async {
  final session = ref.read(sessionProvider);
  if (customer.hasCoordinates || !session.can(Perm.customersUpdate) || !session.can(Perm.mobileSync)) return;

  final outbox = ref.read(customerLocationOutboxProvider);
  // Saved earlier and still waiting for the server.
  if ((await outbox.unconfirmed()).any((e) => e.serverId == customer.id) || !context.mounted) return;

  final fix = await showDialog<LocationFix>(
    context: context,
    barrierDismissible: false,
    builder: (_) => _CustomerLocationDialog(customerName: customer.name),
  );
  if (fix == null || !context.mounted) return;

  // Seven decimals: what the server stores.
  final latitude = fix.latitude.toStringAsFixed(7);
  final longitude = fix.longitude.toStringAsFixed(7);
  final messenger = ScaffoldMessenger.of(context);
  await outbox.enqueue(
    payload: {'customer_id': customer.id, 'latitude': latitude, 'longitude': longitude},
    summary: {'customer_name': customer.name},
    serverId: customer.id,
  );
  await ref.read(snapshotStoreProvider).setCustomerLocation(customer.id, latitude, longitude);
  messenger.showSnackBar(SnackBar(content: Text('Location saved for ${customer.name}.')));
  unawaited(ref.read(syncCoordinatorProvider.notifier).syncNow());
}

class _CustomerLocationDialog extends ConsumerStatefulWidget {
  const _CustomerLocationDialog({required this.customerName});

  final String customerName;

  @override
  ConsumerState<_CustomerLocationDialog> createState() => _CustomerLocationDialogState();
}

class _CustomerLocationDialogState extends ConsumerState<_CustomerLocationDialog> {
  LocationFix? _fix;
  String? _error;
  LocationAccess? _access;
  bool _loading = false;

  @override
  void initState() {
    super.initState();
    _read();
  }

  Future<void> _read() async {
    setState(() {
      _loading = true;
      _error = null;
      _fix = null;
    });
    final platform = ref.read(locationPlatformProvider);
    LocationFix? fix;
    String? error;
    LocationAccess? access;
    try {
      access = await platform.check();
      if (access == LocationAccess.denied) access = await platform.requestForeground();
      error = switch (access) {
        LocationAccess.servicesDisabled => 'Location is turned off on this phone. Turn it on and try again.',
        LocationAccess.denied || LocationAccess.deniedForever => 'The app is not allowed to use the location. Allow it and try again.',
        _ => null,
      };
      if (error == null) fix = await platform.current();
    } catch (_) {
      error = 'No GPS signal. Move to an open place and try again.';
    }
    if (!mounted) return;
    setState(() {
      _loading = false;
      _fix = fix;
      _error = error;
      _access = access;
    });
  }

  @override
  Widget build(BuildContext context) {
    final fix = _fix;
    final platform = ref.read(locationPlatformProvider);
    return AlertDialog(
      title: const Text('Save customer location'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('${widget.customerName} has no saved location. Save it only while you are at the shop.'),
          const SizedBox(height: 14),
          if (_loading) ...[const LinearProgressIndicator(), const SizedBox(height: 8), const Text('Getting live location…')],
          if (_error != null) Text(_error!),
          if (fix != null) ...[
            Text('${fix.latitude.toStringAsFixed(6)}, ${fix.longitude.toStringAsFixed(6)}', style: const TextStyle(fontWeight: FontWeight.w600)),
            if (fix.accuracy != null) Text('Accuracy about ${fix.accuracy!.round()} m'),
          ],
          if (_access == LocationAccess.servicesDisabled)
            TextButton(onPressed: platform.openLocationSettings, child: const Text('Open location settings')),
          if (_access == LocationAccess.deniedForever)
            TextButton(onPressed: platform.openAppSettings, child: const Text('Open app settings')),
        ],
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Skip')),
        TextButton(onPressed: _loading ? null : _read, child: const Text('Retry')),
        FilledButton(onPressed: fix == null ? null : () => Navigator.pop(context, fix), child: const Text('Save')),
      ],
    );
  }
}
