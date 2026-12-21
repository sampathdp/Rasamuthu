import '../../../core/utils/decimal.dart';
import '../../../core/utils/json.dart';
import '../../invoices/data/invoice_models.dart';

/// A payment method from `GET /collections/payment-methods`. Its [code] is what the sync
/// payload sends as `payment_method_code`.
class PaymentMethod {
  const PaymentMethod({required this.code, required this.name, required this.methodType, this.requiresReference = false});

  final String code;
  final String name;

  /// `cash`, `cheque`, `bank_transfer` or `card`.
  final String methodType;
  final bool requiresReference;

  /// Cash and cheques are held by the representative until deposited, so they go into the
  /// representative's own float (BD-12). Everything else reaches a bank account directly.
  bool get collectsIntoFloat => methodType == 'cash' || methodType == 'cheque';

  factory PaymentMethod.fromJson(Map<String, dynamic> j) => PaymentMethod(
    code: asString(j['id']) ?? '',
    name: asString(j['name']) ?? '',
    methodType: asString(j['method_type']) ?? '',
    requiresReference: asBool(j['requires_reference']),
  );
}

/// A cash or bank account from `GET /collections/cash-bank-accounts`.
class CollectionAccount {
  const CollectionAccount({required this.id, required this.code, required this.name, required this.kind, this.isOwnFloat = false});

  final String id;
  final String code;
  final String name;

  /// `cash` or `bank`.
  final String kind;

  /// The signed-in representative's own cash float.
  final bool isOwnFloat;

  factory CollectionAccount.fromJson(Map<String, dynamic> j) => CollectionAccount(
    id: asString(j['id']) ?? '',
    code: asString(j['code']) ?? '',
    name: asString(j['name']) ?? '',
    kind: asString(j['account_kind']) ?? '',
    isOwnFloat: asBool(j['is_own_float']),
  );
}

/// The accounts a representative may collect into with [method]: their own float for cash and
/// cheques, a bank account for transfers and cards. The server enforces the same rule.
List<CollectionAccount> accountsFor(PaymentMethod method, List<CollectionAccount> accounts) =>
    accounts.where((a) => method.collectsIntoFloat ? a.isOwnFloat : a.kind == 'bank').toList();

/// A receipt row from `GET /collections/receipts`.
class ReceiptSummary {
  const ReceiptSummary({
    required this.id,
    required this.receiptNumber,
    required this.status,
    this.receiptDate,
    this.customer,
    this.origin,
    this.totalAmount,
    this.allocatedAmount,
    this.unallocatedAmount,
  });

  final String id;
  final String receiptNumber;

  /// `draft`, `posted` or `reversed`.
  final String status;
  final String? receiptDate;
  final Ref? customer;
  final String? origin;
  final String? totalAmount;
  final String? allocatedAmount;
  final String? unallocatedAmount;

  factory ReceiptSummary.fromJson(Map<String, dynamic> j) => ReceiptSummary(
    id: asString(j['id']) ?? '',
    receiptNumber: asString(j['receipt_number']) ?? '',
    status: asString(j['status']) ?? '',
    receiptDate: asString(j['receipt_date']),
    customer: Ref.fromJson(j['customer']),
    origin: asString(j['origin']),
    totalAmount: asString(j['total_amount']),
    allocatedAmount: asString(j['allocated_amount']),
    unallocatedAmount: asString(j['unallocated_amount']),
  );
}

/// One payment line of a receipt.
class ReceiptPayment {
  const ReceiptPayment({this.amount, this.reference, this.methodName, this.accountName});

  final String? amount;
  final String? reference;
  final String? methodName;
  final String? accountName;

  factory ReceiptPayment.fromJson(Map<String, dynamic> j) => ReceiptPayment(
    amount: asString(j['amount']),
    reference: asString(j['reference']),
    methodName: asString(asMap(j['payment_method'])?['name']),
    accountName: asString(asMap(j['cash_bank_account'])?['name']),
  );
}

/// One invoice a receipt was allocated to.
class ReceiptAllocation {
  const ReceiptAllocation({required this.invoiceNumber, this.invoiceId, this.invoiceDate, this.amount});

  final String invoiceNumber;
  final String? invoiceId;
  final String? invoiceDate;
  final String? amount;

  factory ReceiptAllocation.fromJson(Map<String, dynamic> j) => ReceiptAllocation(
    invoiceNumber: asString(j['invoice_number']) ?? '',
    invoiceId: asString(j['sales_invoice_id']),
    invoiceDate: asString(j['invoice_date']),
    amount: asString(j['amount']),
  );
}

/// A full receipt from `GET /collections/receipts/{id}`: what the payment slip prints.
class CustomerReceipt {
  const CustomerReceipt({
    required this.summary,
    this.salesRepresentative,
    this.notes,
    this.postedAt,
    this.payments = const [],
    this.allocations = const [],
  });

  final ReceiptSummary summary;
  final Ref? salesRepresentative;
  final String? notes;
  final String? postedAt;
  final List<ReceiptPayment> payments;
  final List<ReceiptAllocation> allocations;

  String get id => summary.id;
  String get receiptNumber => summary.receiptNumber;
  String get status => summary.status;

  factory CustomerReceipt.fromJson(Map<String, dynamic> j) => CustomerReceipt(
    summary: ReceiptSummary.fromJson(j),
    salesRepresentative: Ref.fromJson(j['sales_representative']),
    notes: asString(j['notes']),
    postedAt: asString(j['posted_at']),
    payments: asMapList(j['payments']).map(ReceiptPayment.fromJson).toList(),
    allocations: asMapList(j['allocations']).map(ReceiptAllocation.fromJson).toList(),
  );
}

/// One invoice settled by a collection.
class Allocation {
  const Allocation(this.invoice, this.amount);

  final SalesInvoice invoice;
  final Dec amount;
}

/// Spreads [amount] over [invoices] oldest first (by invoice date, then number), each up to its
/// balance due. What is left over stays on the customer's account as unallocated credit.
List<Allocation> allocateOldestFirst(Dec amount, List<SalesInvoice> invoices) {
  final ordered = [...invoices]
    ..sort((a, b) {
      final byDate = (a.invoiceDate ?? '').compareTo(b.invoiceDate ?? '');
      return byDate != 0 ? byDate : a.invoiceNumber.compareTo(b.invoiceNumber);
    });
  final result = <Allocation>[];
  var left = amount;
  for (final invoice in ordered) {
    if (left <= Dec.zero) break;
    final balance = Dec.parse(invoice.balanceDue);
    if (balance <= Dec.zero) continue;
    final take = balance < left ? balance : left;
    result.add(Allocation(invoice, take));
    left = left - take;
  }
  return result;
}

/// The `customer_receipt` sync payload. Amounts are sent with two decimals.
Map<String, dynamic> buildReceiptPayload({
  required String customerId,
  required String receiptDate,
  required PaymentMethod method,
  required CollectionAccount account,
  required Dec amount,
  String? reference,
  String? chequeDate,
  String? notes,
  List<Allocation> allocations = const [],
  Dec? openingAmount,
}) => {
  'customer_id': customerId,
  'receipt_date': receiptDate,
  if (notes != null && notes.trim().isNotEmpty) 'notes': notes.trim(),
  'payments': [
    {
      'payment_method_code': method.code,
      'cash_bank_account_id': account.id,
      'amount': amount.toFixed(2),
      if (reference != null && reference.trim().isNotEmpty) 'reference': reference.trim(),
      if (chequeDate != null) 'cheque_date': chequeDate,
    },
  ],
  if (openingAmount != null && openingAmount > Dec.zero) 'opening_balance_amount': openingAmount.toFixed(2),
  'allocations': [
    for (final a in allocations) {'invoice': a.invoice.id, 'amount': a.amount.toFixed(2)},
  ],
};
