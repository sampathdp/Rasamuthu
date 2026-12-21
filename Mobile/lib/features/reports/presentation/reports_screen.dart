import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';

/// Every report in the app. A new report gets its entry here.
class ReportsScreen extends StatelessWidget {
  const ReportsScreen({super.key});

  static const _reports = [
    (Icons.event_note_rounded, 'Daily report', 'Sales and collections, day by day', '/reports/daily'),
    (Icons.calendar_month_rounded, 'Monthly report', 'Sales and collections, month by month', '/reports/monthly'),
    (Icons.today_rounded, 'Daily summary', 'Sales, collections and returns for one day', '/reports/daily-summary'),
    (Icons.bar_chart_rounded, 'Sales summary', 'By day or by customer, with PDF', '/reports/sales-summary'),
    (Icons.category_rounded, 'Item-wise sales', 'Quantity and value of each item', '/reports/item-sales'),
  ];

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Reports')),
        body: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
          for (final (icon, title, subtitle, path) in _reports)
            Card(
              child: ListTile(
                leading: Icon(icon, color: AppColors.accent),
                title: Text(title),
                subtitle: Text(subtitle),
                trailing: const Icon(Icons.chevron_right_rounded),
                onTap: () => context.push(path),
              ),
            ),
        ]),
      );
}
