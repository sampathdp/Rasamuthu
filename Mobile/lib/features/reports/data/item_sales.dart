import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/json.dart';

/// One product of `GET reports/item-sales`. Amounts are net of posted returns;
/// quantities are in the product's base unit.
class ItemSalesLine {
  const ItemSalesLine({
    required this.code,
    required this.name,
    required this.unit,
    required this.sold,
    required this.free,
    required this.returned,
    required this.returns,
    required this.net,
    required this.total,
  });

  factory ItemSalesLine.fromJson(Map<String, dynamic> json) => ItemSalesLine(
        code: asString(json['product_code']) ?? '',
        name: asString(json['product_name']) ?? 'Unknown item',
        unit: asString(json['unit']) ?? '',
        sold: Dec.parse(asString(json['sold_quantity'])),
        free: Dec.parse(asString(json['free_quantity'])),
        returned: Dec.parse(asString(json['returned_quantity'])),
        returns: Dec.parse(asString(json['returns_total'])),
        net: Dec.parse(asString(json['net_sales'])),
        total: Dec.parse(asString(json['gross_sales'])),
      );

  final String code;
  final String name;
  final String unit;
  final Dec sold;
  final Dec free;
  final Dec returned;
  final Dec returns;
  final Dec net;
  final Dec total;
}

/// What to report on. The server limits a representative to their own sales.
typedef ItemSalesQuery = ({String from, String to});

final itemSalesProvider = FutureProvider.autoDispose.family<List<ItemSalesLine>, ItemSalesQuery>((ref, query) async {
  final data = await ref.watch(apiClientProvider).getData('reports/item-sales', query: {
    'date_from': query.from,
    'date_to': query.to,
  });
  return asMapList(asMap(data)?['rows']).map(ItemSalesLine.fromJson).toList();
});
