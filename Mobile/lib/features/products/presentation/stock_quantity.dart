import 'package:flutter/material.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';

/// Up to this quantity, stock is shown as running low.
final lowStockLimit = Dec.fromInt(10);

/// Green when available, orange when running low, red when there is none.
Color stockColor(Dec value) => value <= Dec.zero
    ? AppColors.danger
    : value <= lowStockLimit
    ? AppColors.warning
    : AppColors.success;

/// The available quantity of a product, coloured by [stockColor].
class StockQuantity extends StatelessWidget {
  const StockQuantity({super.key, required this.value, this.unit, this.label});

  /// Server quantity text; null means no stock is recorded.
  final String? value;
  final String? unit;
  final String? label;

  @override
  Widget build(BuildContext context) {
    final amount = Dec.tryParse(value) ?? Dec.zero;
    final color = stockColor(amount);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(color: color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(8)),
      child: Text(
        [if (label != null) '$label:', quantity(amount.toFixed(4)), if (unit != null) unit!].join(' '),
        style: TextStyle(color: color, fontWeight: FontWeight.w700, fontSize: 13),
      ),
    );
  }
}
