import '../../../core/utils/json.dart';

/// One line of `GET inventory/movements` for the representative's own vehicle.
class StockMovementRow {
  const StockMovementRow({
    required this.id,
    required this.date,
    required this.type,
    required this.productName,
    this.productCode,
    required this.quantity,
    this.reference,
  });

  final String id;
  final String date;
  final String type;
  final String productName;
  final String? productCode;
  final String quantity;
  final String? reference;

  bool get isInbound => !quantity.startsWith('-');

  factory StockMovementRow.fromJson(Map<String, dynamic> j) => StockMovementRow(
    id: asString(j['id']) ?? '',
    date: asString(j['movement_date']) ?? '',
    type: asString(j['movement_type']) ?? '',
    productName: asString(j['product_name']) ?? '',
    productCode: asString(j['product_code']),
    quantity: asString(j['quantity']) ?? '0',
    reference: asString(j['source_reference']),
  );
}

class LoadingSheetItem {
  const LoadingSheetItem({
    required this.productName,
    this.productCode,
    required this.quantity,
    this.unit,
  });

  final String productName;
  final String? productCode;
  final String quantity;
  final String? unit;

  factory LoadingSheetItem.fromJson(Map<String, dynamic> j) {
    final product = asMap(j['product']) ?? const {};
    return LoadingSheetItem(
      productName: asString(product['name']) ?? '',
      productCode: asString(product['code']),
      quantity: asString(j['quantity']) ?? '0',
      unit: asString(j['unit']),
    );
  }
}

/// A load, return or damaged-goods sheet of the representative's vehicle.
class LoadingSheet {
  const LoadingSheet({
    required this.id,
    required this.number,
    required this.type,
    required this.date,
    required this.status,
    this.confirmation,
    this.vehicle,
    this.representative,
    this.issuedBy,
    this.receivedBy,
    this.issuedAt,
    this.confirmedAt,
    this.reason,
    this.notes,
    this.items = const [],
  });

  final String id;
  final String number;
  final String type;
  final String date;
  final String status;
  final String? confirmation;
  final String? vehicle;
  final String? representative;
  final String? issuedBy;
  final String? receivedBy;
  final String? issuedAt;
  final String? confirmedAt;
  final String? reason;
  final String? notes;
  final List<LoadingSheetItem> items;

  bool get needsConfirmation => type == 'load' && confirmation == 'pending';

  String get typeLabel => switch (type) {
    'load' => 'Loading sheet',
    'return' => 'Return sheet',
    'damage' => 'Damaged goods',
    _ => 'Sheet',
  };

  factory LoadingSheet.fromJson(Map<String, dynamic> j) => LoadingSheet(
    id: asString(j['id']) ?? '',
    number: asString(j['sheet_number']) ?? '',
    type: asString(j['type']) ?? '',
    date: asString(j['transfer_date']) ?? '',
    status: asString(j['status']) ?? '',
    confirmation: asString(j['confirmation_status']),
    vehicle: asString(asMap(j['vehicle'])?['registration_number']),
    representative: asString(asMap(j['sales_representative'])?['name']),
    issuedBy: asString(asMap(j['issued_by'])?['name']),
    receivedBy: asString(asMap(j['received_by'])?['name']),
    issuedAt: asString(j['issued_at']),
    confirmedAt: asString(j['confirmed_at']),
    reason: asString(j['reason']),
    notes: asString(j['notes']),
    items: asMapList(
      j['items'],
    ).map(LoadingSheetItem.fromJson).toList(growable: false),
  );
}
