import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/state_views.dart';
import '../application/session_controller.dart';
import '../data/auth_models.dart';
import 'sign_out.dart';

/// Shown after sign-in while the device is not approved for sending data.
class DeviceGateScreen extends ConsumerStatefulWidget {
  const DeviceGateScreen({super.key});

  @override
  ConsumerState<DeviceGateScreen> createState() => _DeviceGateScreenState();
}

class _DeviceGateScreenState extends ConsumerState<DeviceGateScreen> {
  bool _checking = false;

  Future<void> _check() async {
    setState(() => _checking = true);
    await ref.read(sessionProvider.notifier).refreshDevice();
    if (mounted) setState(() => _checking = false);
  }

  @override
  Widget build(BuildContext context) {
    final s = ref.watch(sessionProvider);
    final (icon, title, message, tone) = switch (s.device) {
      DeviceApproval.pending => (
          Icons.hourglass_top_rounded,
          'Waiting for approval',
          'This phone has been registered with the ERP. An administrator must approve it and assign it to you before you can submit invoices or share location.',
          NoticeTone.info,
        ),
      DeviceApproval.blocked => (
          Icons.block_rounded,
          'Device blocked',
          'An administrator has blocked this device. Contact your manager.',
          NoticeTone.danger,
        ),
      DeviceApproval.retired => (
          Icons.phonelink_erase_rounded,
          'Device retired',
          'This device is retired in the ERP. Contact your manager.',
          NoticeTone.danger,
        ),
      DeviceApproval.notPermitted => (
          Icons.lock_outline_rounded,
          'Mobile access not permitted',
          'Your ERP role does not include mobile synchronisation, so invoices and location cannot be sent from this app.',
          NoticeTone.warning,
        ),
      DeviceApproval.error => (
          Icons.wifi_off_rounded,
          'Could not check this device',
          s.deviceError ?? 'The device registration could not be checked.',
          NoticeTone.warning,
        ),
      _ => (Icons.phone_android_rounded, 'Checking device', 'Checking the device status with the ERP…', NoticeTone.info),
    };

    return Scaffold(
      body: SafeArea(
        child: ListView(padding: const EdgeInsets.all(24), children: [
          const SizedBox(height: 24),
          Center(
            child: Container(
              padding: const EdgeInsets.all(22),
              decoration: const BoxDecoration(color: AppColors.accentSoft, shape: BoxShape.circle),
              child: Icon(icon, size: 44, color: AppColors.accent),
            ),
          ),
          const SizedBox(height: 18),
          Text(title, textAlign: TextAlign.center, style: Theme.of(context).textTheme.headlineSmall),
          const SizedBox(height: 14),
          Notice(message: message, tone: tone),
          if (s.deviceId != null && s.deviceId!.isNotEmpty) ...[
            const SizedBox(height: 16),
            Card(
              child: ListTile(
                title: const Text('Device id for the administrator'),
                subtitle: SelectableText(s.deviceId!, style: const TextStyle(fontFamily: 'monospace', fontSize: 13)),
                trailing: IconButton(
                  tooltip: 'Copy',
                  icon: const Icon(Icons.copy_rounded),
                  onPressed: () async {
                    await Clipboard.setData(ClipboardData(text: s.deviceId!));
                    if (context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Device id copied')));
                    }
                  },
                ),
              ),
            ),
          ],
          const SizedBox(height: 20),
          FilledButton.icon(
            onPressed: _checking ? null : _check,
            icon: _checking
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                : const Icon(Icons.refresh_rounded),
            label: const Text('Check approval again'),
          ),
          const SizedBox(height: 10),
          OutlinedButton(
            onPressed: () => ref.read(sessionProvider.notifier).continueViewOnly(),
            child: const Text('Continue in view-only mode'),
          ),
          const SizedBox(height: 6),
          const Text(
            'View-only: you can look up customers, products, stock and your invoices. Submitting invoices and sending location stay disabled.',
            textAlign: TextAlign.center,
            style: TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
          ),
          const SizedBox(height: 16),
          TextButton(onPressed: () async {
              if (await confirmSignOut(context, ref, always: false)) await ref.read(sessionProvider.notifier).logout();
            }, child: const Text('Sign out')),
        ]),
      ),
    );
  }
}
