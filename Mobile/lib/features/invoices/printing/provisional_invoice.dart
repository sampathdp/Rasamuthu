import '../../../core/utils/decimal.dart';
import '../../../core/utils/json.dart';
import '../data/invoice_models.dart';
import '../data/invoice_outbox.dart';

/// Rebuilds the invoice a representative saw on screen from the data stored with an outbox
/// entry, so it can be printed before the server has confirmed it.
///
/// The invoice number is the one reserved for this representative, which the server keeps when
/// it posts the invoice. Amounts are the phone's preview: the server recalculates on posting,
/// so an invoice printed this way is only as reliable as the morning's saved prices and stock.
/// Returns `null` for entries made before offline numbering existed (they have no number).
SalesInvoice? provisionalInvoice(OutboxEntry entry) {
  final r = asMap(entry.summary['receipt']);
  final number = asString(r?['invoice_number']);
  if (r == null || number == null) return null;

  final credit = r['sale_type'] == 'credit';
  final lines = asMapList(r['lines']);
  final returned = Dec.tryParse(asString(r['return_total'])) ?? Dec.zero;
  final grand = Dec.tryParse(asString(r['grand_total'])) ?? Dec.zero;
  final due = (grand > returned ? grand - returned : Dec.zero).toFixed(2);
  return SalesInvoice(
    id: entry.clientTransactionId,
    invoiceNumber: number,
    saleType: asString(r['sale_type']) ?? 'cash',
    status: 'posted',
    paymentStatus: credit ? 'unpaid' : 'paid',
    invoiceDate: asString(r['invoice_date']),
    dueDate: asString(r['invoice_date']),
    customer: Ref(id: '', code: asString(r['customer_code']), name: asString(r['customer_name'])),
    salesRepresentative: asString(r['representative_name']) == null ? null : Ref(id: '', name: asString(r['representative_name'])),
    notes: asString(r['notes']),
    pricesIncludeTax: asBool(r['prices_include_tax']),
    grossTotal: asString(r['gross_total']),
    discountTotal: asString(r['discount_total']),
    taxTotal: asString(r['tax_total']),
    grandTotal: asString(r['grand_total']),
    amountCredited: returned.toFixed(2),
    amountPaid: credit ? '0.00' : due,
    balanceDue: credit ? due : '0.00',
    items: [
      for (var i = 0; i < lines.length; i++)
        InvoiceLine(
          lineNumber: i + 1,
          productCode: asString(lines[i]['code']),
          productName: asString(lines[i]['name']),
          quantity: asString(lines[i]['quantity']),
          unitPrice: asString(lines[i]['unit_price']),
          discountAmount: asString(lines[i]['discount_amount']),
          lineTotal: asString(lines[i]['line_total']),
        ),
    ],
  );
}
