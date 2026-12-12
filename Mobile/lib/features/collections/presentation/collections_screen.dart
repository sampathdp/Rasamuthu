import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';

/// Collections are blocked by missing backend APIs (see docs/MOBILE_BACKEND_API_AUDIT.md, G9-G11).
/// This screen states that plainly and points to the outstanding invoices that do exist.
class CollectionsScreen extends StatelessWidget {
  const CollectionsScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Collections')),
        body: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
          const Notice(
            tone: NoticeTone.warning,
            title: 'Not available yet',
            message: 'Recording collections from the app needs ERP services that are not available yet:\n'
                '• a list of payment methods and cash/bank accounts to collect into,\n'
                '• a list of your receipts (collection history),\n'
                '• deposit slip upload.\n\n'
                'No collection is recorded or simulated on this phone. Record collections in the ERP office until these services are added.',
          ),
          const SizedBox(height: 16),
          SectionCard(
            title: 'What you can do now',
            child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              const Text('Open a customer to see the outstanding balance and unpaid invoices from the ERP.',
                  style: TextStyle(color: AppColors.fgMuted)),
              const SizedBox(height: 12),
              OutlinedButton.icon(
                onPressed: () => context.go('/customers'),
                icon: const Icon(Icons.storefront_outlined),
                label: const Text('Open customers'),
              ),
            ]),
          ),
          const SizedBox(height: 24),
          const EmptyView(
            icon: Icons.payments_outlined,
            title: 'No collections on this phone',
            message: 'Collection history will appear here once the ERP provides it.',
          ),
        ]),
      );
}
