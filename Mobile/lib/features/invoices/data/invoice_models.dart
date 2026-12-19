import '../../../core/utils/json.dart';

class InvoiceLineTax {
  const InvoiceLineTax({this.rate, this.taxableAmount, this.taxAmount, this.taxTypeId});

  final String? rate;
  final String? taxableAmount;
  final String? taxAmount;
  final String? taxTypeId;

  factory InvoiceLineTax.fromJson(Map<String, dynamic> j) => InvoiceLineTax(
    rate: asString(j['rate']),
    taxableAmount: asString(j['taxable_amount']),
    taxAmount: asString(j['tax_amount']),
    taxTypeId: asString(j['tax_type_id']),
  );
}

class InvoiceLine {
  const InvoiceLine({
    required this.lineNumber,
    this.productId,
    this.productCode,
    this.productName,
    this.quantity,
    this.unitPrice,
    this.grossAmount,
    this.discountAmount,
    this.netAmount,
    this.taxAmount,
    this.lineTotal,
    this.isFreeIssue = false,
    this.taxes = const [],
  });

  final int lineNumber;
  final String? productId;
  final String? productCode;
  final String? productName;
  final String? quantity;
  final String? unitPrice;
  final String? grossAmount;
  final String? discountAmount;
  final String? netAmount;
  final String? taxAmount;
  final String? lineTotal;
  final bool isFreeIssue;
  final List<InvoiceLineTax> taxes;

  factory InvoiceLine.fromJson(Map<String, dynamic> j) => InvoiceLine(
    lineNumber: asInt(j['line_number']) ?? 0,
    productId: asString(j['product_id']),
    productCode: asString(j['product_code']),
    productName: asString(j['product_name']),
    quantity: asString(j['quantity']),
    unitPrice: asString(j['unit_price']),
    grossAmount: asString(j['gross_amount']),
    discountAmount: asString(j['discount_amount']),
    netAmount: asString(j['net_amount']),
    taxAmount: asString(j['tax_amount']),
    lineTotal: asString(j['line_total']),
    isFreeIssue: asBool(j['is_free_issue']),
    taxes: asMapList(j['taxes']).map(InvoiceLineTax.fromJson).toList(),
  );
}

/// Money paid towards an invoice by one method.
class InvoicePayment {
  const InvoicePayment({required this.method, required this.amount, this.reference, this.chequeDate});

  final String method;
  final String amount;
  final String? reference;
  final String? chequeDate;

  factory InvoicePayment.fromJson(Map<String, dynamic> j) => InvoicePayment(
    method: asString(j['method']) ?? '',
    amount: asString(j['amount']) ?? '0',
    reference: asString(j['reference']),
    chequeDate: asString(j['cheque_date']),
  );
}

/// `SalesInvoiceResource` from the backend. All amounts are the server's.
class SalesInvoice {
  const SalesInvoice({
    required this.id,
    required this.invoiceNumber,
    required this.saleType,
    required this.status,
    required this.paymentStatus,
    this.origin,
    this.clientReference,
    this.invoiceDate,
    this.dueDate,
    this.customer,
    this.salesRepresentative,
    this.warehouse,
    this.branch,
    this.notes,
    this.pricesIncludeTax = false,
    this.grossTotal,
    this.discountTotal,
    this.netTotal,
    this.taxTotal,
    this.grandTotal,
    this.amountPaid,
    this.amountCredited,
    this.balanceDue,
    this.postedAt,
    this.items = const [],
    this.payments = const [],
    this.returns = const [],
  });

  final String id;
  final String invoiceNumber;
  final String saleType;
  final String status;
  final String paymentStatus;
  final String? origin;
  final String? clientReference;
  final String? invoiceDate;
  final String? dueDate;
  final Ref? customer;
  final Ref? salesRepresentative;
  final Ref? warehouse;

  /// Identity of the branch that issued the invoice, as sent by the server.
  final Map<String, dynamic>? branch;
  final String? notes;
  final bool pricesIncludeTax;
  final String? grossTotal;
  final String? discountTotal;
  final String? netTotal;
  final String? taxTotal;
  final String? grandTotal;
  final String? amountPaid;
  final String? amountCredited;
  final String? balanceDue;
  final String? postedAt;
  final List<InvoiceLine> items;
  final List<InvoicePayment> payments;

  /// Goods handed back against this invoice.
  final List<InvoiceLine> returns;

  factory SalesInvoice.fromJson(Map<String, dynamic> j) => SalesInvoice(
    id: asString(j['id']) ?? '',
    invoiceNumber: asString(j['invoice_number']) ?? '',
    saleType: asString(j['sale_type']) ?? '',
    status: asString(j['status']) ?? '',
    paymentStatus: asString(j['payment_status']) ?? '',
    origin: asString(j['origin']),
    clientReference: asString(j['client_reference']),
    invoiceDate: asString(j['invoice_date']),
    dueDate: asString(j['due_date']),
    customer: Ref.fromJson(j['customer']),
    salesRepresentative: Ref.fromJson(j['sales_representative']),
    warehouse: Ref.fromJson(j['warehouse']),
    branch: asMap(j['branch']),
    notes: asString(j['notes']),
    pricesIncludeTax: asBool(j['prices_include_tax']),
    grossTotal: asString(j['gross_total']),
    discountTotal: asString(j['discount_total']),
    netTotal: asString(j['net_total']),
    taxTotal: asString(j['tax_total']),
    grandTotal: asString(j['grand_total']),
    amountPaid: asString(j['amount_paid']),
    amountCredited: asString(j['amount_credited']),
    balanceDue: asString(j['balance_due']),
    postedAt: asString(j['posted_at']),
    items: asMapList(j['items']).map(InvoiceLine.fromJson).toList(),
    payments: asMapList(j['payments']).map(InvoicePayment.fromJson).toList(),
    returns: asMapList(j['returns']).map(InvoiceLine.fromJson).toList(),
  );
}

/// Filters accepted by `GET /sales/invoices`.
class InvoiceQuery {
  const InvoiceQuery({this.customerId, this.status, this.paymentStatus, this.dateFrom, this.dateTo});

  final String? customerId;
  final String? status;
  final String? paymentStatus;
  final String? dateFrom;
  final String? dateTo;

  Map<String, dynamic> toQuery() => {
    'customer_id': customerId,
    'status': status,
    'payment_status': paymentStatus,
    'date_from': dateFrom,
    'date_to': dateTo,
  };

  @override
  bool operator ==(Object other) =>
      other is InvoiceQuery &&
      other.customerId == customerId &&
      other.status == status &&
      other.paymentStatus == paymentStatus &&
      other.dateFrom == dateFrom &&
      other.dateTo == dateTo;

  @override
  int get hashCode => Object.hash(customerId, status, paymentStatus, dateFrom, dateTo);
}
