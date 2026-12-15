import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../data/stock_repository.dart';

class LoadingSheetScreen extends ConsumerStatefulWidget {
  const LoadingSheetScreen({super.key, required this.sheetId});

  final String sheetId;

  @override
  ConsumerState<LoadingSheetScreen> createState() => _LoadingSheetScreenState();
}

class _LoadingSheetScreenState extends ConsumerState<LoadingSheetScreen> {
  bool _busy = false;

  Future<void> _confirm() async {
    final messenger = ScaffoldMessenger.of(context);
    setState(() => _busy = true);
    try {
      await ref.read(stockRepositoryProvider).confirm(widget.sheetId);
      ref.invalidate(loadingSheetProvider(widget.sheetId));
      messenger.showSnackBar(
        const SnackBar(content: Text('Receipt confirmed')),
      );
    } catch (e) {
      messenger.showSnackBar(
        SnackBar(content: Text('Could not confirm receipt: $e')),
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final sheet = ref.watch(loadingSheetProvider(widget.sheetId));
    final canConfirm = ref
        .watch(sessionProvider)
        .can(Perm.loadingSheetsConfirm);

    return Scaffold(
      appBar: AppBar(title: const Text('Loading sheet')),
      body: sheet.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (e, _) => ErrorView(
          error: e,
          onRetry: () => ref.invalidate(loadingSheetProvider(widget.sheetId)),
        ),
        data: (s) => ListView(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
          children: [
            SectionCard(
              title: s.number,
              trailing: StatusChip(
                s.needsConfirmation ? 'pending' : (s.confirmation ?? s.status),
              ),
              child: Column(
                children: [
                  InfoRow('Type', s.typeLabel),
                  InfoRow('Date', businessDate(s.date)),
                  InfoRow('Representative', s.representative),
                  InfoRow('Vehicle', s.vehicle),
                  InfoRow('Issued by', s.issuedBy),
                  InfoRow('Issued at', timestamp(s.issuedAt)),
                  InfoRow('Received by', s.receivedBy),
                  if (s.confirmedAt != null)
                    InfoRow('Confirmed at', timestamp(s.confirmedAt)),
                  if (s.reason != null) InfoRow('Reason', s.reason),
                  if (s.notes != null) InfoRow('Notes', s.notes),
                ],
              ),
            ),
            const SizedBox(height: 12),
            SectionCard(
              title: 'Products',
              child: Column(
                children: [
                  for (final item in s.items)
                    Padding(
                      padding: const EdgeInsets.symmetric(vertical: 6),
                      child: Row(
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  item.productName,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                                Text(
                                  item.productCode ?? '',
                                  style: const TextStyle(
                                    color: AppColors.fgMuted,
                                    fontSize: 12,
                                  ),
                                ),
                              ],
                            ),
                          ),
                          Text(
                            '${quantity(item.quantity)} ${item.unit ?? ''}',
                            style: const TextStyle(fontWeight: FontWeight.w700),
                          ),
                        ],
                      ),
                    ),
                ],
              ),
            ),
            if (s.needsConfirmation && canConfirm) ...[
              const SizedBox(height: 16),
              FilledButton.icon(
                onPressed: _busy ? null : _confirm,
                icon: _busy
                    ? const SizedBox(
                        width: 18,
                        height: 18,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : const Icon(Icons.check_circle_outline_rounded),
                label: const Text('Confirm goods received'),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
