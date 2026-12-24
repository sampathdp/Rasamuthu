import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/offline/invoice_numbers.dart';
import '../../../core/providers.dart';
import '../../../core/sync/sync_coordinator.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../collections/data/collection_models.dart';
import '../../customers/data/customer_models.dart';
import '../../customers/data/customer_repository.dart';
import '../../location/application/tracking_controller.dart';
import '../../products/data/product_models.dart';
import '../../products/data/product_repository.dart';
import '../data/invoice_outbox.dart';

enum SaleType { cash, credit }

/// Remote value with explicit loading / error states.
class Remote<T> {
  const Remote.loading() : value = null, error = null, isLoading = true, hasValue = false;
  const Remote.data(this.value) : error = null, isLoading = false, hasValue = true;
  const Remote.error(Object this.error) : value = null, isLoading = false, hasValue = false;
  const Remote.none() : value = null, error = null, isLoading = false, hasValue = false;

  final T? value;
  final Object? error;
  final bool isLoading;

  /// True when the server answered (the value itself may be null, e.g. "no stock row").
  final bool hasValue;
}

class DraftLine {
  const DraftLine({
    required this.key,
    required this.product,
    this.quantityText = '1',
    this.discountPercentText = '',
    this.priceText = '',
    this.price = const Remote.loading(),
    this.tiers = const Remote.none(),
    this.stock = const Remote.none(),
    this.discount = const Remote.none(),
    this.tax = const Remote.none(),
  });

  final int key;
  final Product product;
  final String quantityText;
  final String discountPercentText;

  /// Unit price typed by the representative; empty means the configured price.
  final String priceText;
  final Remote<PriceLookup> price;

  /// Batch prices of the quantity, oldest stock first.
  final Remote<List<PriceTier>> tiers;
  final Remote<StockBalance?> stock;
  final Remote<DiscountCheck> discount;
  final Remote<TaxPreview> tax;

  Dec? get quantity {
    final q = Dec.tryParse(quantityText);
    if (q == null || q.isNegative || q.isZero) return null;
    if (quantityText.contains('.') && quantityText.split('.').last.length > 4) return null;
    return q;
  }

  Dec get discountPercent => Dec.tryParse(discountPercentText) ?? Dec.zero;

  bool get hasDiscount => !discountPercent.isZero;

  bool get hasPriceOverride => priceText.isNotEmpty;

  /// The price typed by the representative, or null when it is not a valid amount.
  Dec? get overridePrice {
    final v = Dec.tryParse(priceText);
    if (v == null || v.isNegative || v.isZero) return null;
    if (priceText.contains('.') && priceText.split('.').last.length > 4) return null;
    return v;
  }

  /// The batch prices in force: none when a price was typed, or while they are out of date.
  List<PriceTier> get batchTiers {
    final parts = tiers.value;
    if (hasPriceOverride || parts == null || parts.isEmpty) return const [];
    return parts.fold(Dec.zero, (sum, t) => sum + t.quantity) == quantity ? parts : const [];
  }

  /// The unit price the invoice will use: the typed price, else the oldest batch's, else the
  /// configured one.
  Dec? get unitPrice {
    if (hasPriceOverride) return overridePrice;
    if (batchTiers.isNotEmpty) return batchTiers.first.price;
    final p = price.value;
    if (p == null || !p.found) return null;
    return Dec.tryParse(p.price);
  }

  /// Price x quantity, both from the server/representative, rounded to 2 places.
  /// A preview only: the posted invoice carries the authoritative amounts.
  Dec? get grossPreview {
    if (batchTiers.isNotEmpty) return batchTiers.fold<Dec>(Dec.zero, (sum, t) => sum + (t.price * t.quantity).round(2));
    final p = unitPrice;
    final q = quantity;
    if (p == null || q == null) return null;
    return (p * q).round(2);
  }

  /// Discount amount as returned by the server discount check.
  Dec? get discountPreview {
    if (!hasDiscount) return Dec.zero;
    final d = discount.value;
    if (d == null) return null;
    return Dec.tryParse(d.discountAmount);
  }

  Dec? get netPreview {
    final g = grossPreview;
    final d = discountPreview;
    if (g == null || d == null) return null;
    return g - d;
  }

  /// Blocking problems for this line, in plain words.
  List<String> get problems {
    final out = <String>[];
    if (quantity == null) out.add('Enter a quantity greater than zero (up to 4 decimals).');
    final pd = Dec.tryParse(discountPercentText);
    if (discountPercentText.isNotEmpty && (pd == null || pd.isNegative || pd > Dec.fromInt(100))) {
      out.add('Discount must be between 0 and 100%.');
    }
    if (hasPriceOverride && overridePrice == null) out.add('Enter a price greater than zero (up to 4 decimals).');
    final minimum = Dec.tryParse(price.value?.minimumPrice);
    final typed = overridePrice;
    if (typed != null && minimum != null && typed < minimum) {
      out.add('Price is below the minimum selling price ${money(price.value!.minimumPrice)}.');
    }
    if (!hasPriceOverride && batchTiers.isEmpty) {
      if (price.error != null) out.add(_errorText(price.error!));
      if (price.value != null && !price.value!.found) out.add('No selling price is configured for this product.');
    }
    final dc = discount.value;
    if (hasDiscount && dc != null && dc.limitsConfigured && !dc.withinLimits && !dc.canOverride) {
      out.add('Discount exceeds the allowed limit${dc.maxPercent != null ? ' (max ${quantity2(dc.maxPercent)}%)' : ''}.');
    }
    if (discount.error != null) out.add(_errorText(discount.error!));
    return out;
  }

  /// Non-blocking warnings (the server makes the final stock decision).
  List<String> get warnings => warningsWith(Dec.zero);

  /// [free] is what the invoice also gives away of this product, in base units: it leaves the
  /// same stock.
  List<String> warningsWith(Dec free) {
    final out = <String>[];
    final s = stock.value;
    if (product.isStockTracked && stock.hasValue && s == null) {
      // No balance row: nothing recorded in this warehouse.
      out.add('No stock recorded in the selected warehouse.');
    }
    // Compare only when the balance can be put in the same unit as the quantity.
    if (s != null && quantity != null) {
      final factor = s.unit == product.baseUnit?.code ? product.invoiceUnitFactor : (s.unit == product.invoiceUnit?.code ? Dec.fromInt(1) : null);
      final available = Dec.tryParse(s.quantity);
      if (factor != null && available != null) {
        final needed = quantity! * factor + free;
        if (needed > available) {
          final limit = product.isBatchTracked ? Dec.zero : Dec.tryParse(product.negativeStockLimit ?? '') ?? Dec.zero;
          final withFree = free.isZero ? '' : ' ${quantity2(needed.toFixed(4))} needed with the free issue.';
          out.add(needed > available + limit
              ? 'Only ${quantity2(s.quantity)} ${s.unit} in stock.$withFree This is over the negative billing limit.'
              : 'Only ${quantity2(s.quantity)} ${s.unit} in stock.$withFree Stock will go below zero.');
        }
      }
    }
    return out;
  }

  DraftLine copyWith({
    String? quantityText,
    String? discountPercentText,
    String? priceText,
    Remote<PriceLookup>? price,
    Remote<List<PriceTier>>? tiers,
    Remote<StockBalance?>? stock,
    Remote<DiscountCheck>? discount,
    Remote<TaxPreview>? tax,
  }) => DraftLine(
    key: key,
    product: product,
    quantityText: quantityText ?? this.quantityText,
    discountPercentText: discountPercentText ?? this.discountPercentText,
    priceText: priceText ?? this.priceText,
    price: price ?? this.price,
    tiers: tiers ?? this.tiers,
    stock: stock ?? this.stock,
    discount: discount ?? this.discount,
    tax: tax ?? this.tax,
  );

  static String _errorText(Object e) => e is ApiException ? e.userMessage : e.toString();
}

String quantity2(String? v) => quantity(v);

/// Goods a line earns free under its product's rule. Added by the app, never typed.
class DraftFreeIssue {
  const DraftFreeIssue({required this.rule, required this.quantity});

  final FreeIssueRule rule;

  /// In the free product's base unit.
  final Dec quantity;
}

/// Goods the customer hands back with this sale; their value is deducted from the invoice.
class DraftReturn {
  const DraftReturn({
    required this.key,
    required this.product,
    this.quantityText = '1',
    this.priceText = '',
    this.condition = 'expired',
    this.price = const Remote.loading(),
  });

  final int key;
  final Product product;
  final String quantityText;

  /// Credit price typed by the representative; empty means the configured price.
  final String priceText;

  /// `sellable`, `damaged` or `expired`.
  final String condition;
  final Remote<PriceLookup> price;

  Dec? get quantity => _positive(quantityText);
  Dec? get unitPrice => priceText.isEmpty ? Dec.tryParse(price.value?.price) : _positive(priceText);

  Dec? get valuePreview {
    final q = quantity;
    final p = unitPrice;
    return q == null || p == null ? null : (p * q).round(2);
  }

  String? get problem {
    if (quantity == null) return 'Enter the returned quantity.';
    if (priceText.isNotEmpty && unitPrice == null) return 'Enter a credit price greater than zero.';
    return null;
  }

  static Dec? _positive(String text) {
    final v = Dec.tryParse(text);
    return v == null || v <= Dec.zero ? null : v;
  }

  DraftReturn copyWith({String? quantityText, String? priceText, String? condition, Remote<PriceLookup>? price}) => DraftReturn(
    key: key,
    product: product,
    quantityText: quantityText ?? this.quantityText,
    priceText: priceText ?? this.priceText,
    condition: condition ?? this.condition,
    price: price ?? this.price,
  );
}

/// Money the customer hands over with a credit sale. One invoice may carry several, for example
/// part in cash and part by cheque.
class DraftPayment {
  const DraftPayment({this.key = 0, required this.method, required this.account, required this.amount, this.reference = '', this.chequeDate});

  final int key;
  final PaymentMethod method;
  final CollectionAccount account;
  final Dec amount;
  final String reference;

  /// `yyyy-MM-dd`, for cheques only.
  final String? chequeDate;

  DraftPayment withKey(int key) =>
      DraftPayment(key: key, method: method, account: account, amount: amount, reference: reference, chequeDate: chequeDate);
}

class InvoiceDraft {
  const InvoiceDraft({
    this.customer,
    this.warehouse,
    this.saleType = SaleType.cash,
    this.lines = const [],
    this.returns = const [],
    this.payments = const [],
    this.notes = '',
    this.credit = const Remote.none(),
    this.submitting = false,
    this.lastOutcome,
  });

  final Customer? customer;
  final Warehouse? warehouse;
  final SaleType saleType;
  final List<DraftLine> lines;
  final List<DraftReturn> returns;

  /// Kept while the sale type changes; only a credit sale uses them (see [creditPayments]).
  final List<DraftPayment> payments;
  final String notes;
  final Remote<CreditCheck> credit;
  final bool submitting;
  final SubmitOutcome? lastOutcome;

  /// What the lines earn free today, by the same rule as the server: every full buy quantity.
  List<DraftFreeIssue> get freeIssues {
    final today = todayColombo();
    final out = <DraftFreeIssue>[];
    for (final l in lines) {
      final rule = l.product.freeIssue;
      final entered = l.quantity;
      final factor = l.product.invoiceUnitFactor;
      if (rule == null || entered == null || factor == null || !rule.validOn(today)) continue;
      final free = (entered * factor).wholeTimes(rule.buyQuantity) * rule.freeQuantity;
      if (free > Dec.zero) out.add(DraftFreeIssue(rule: rule, quantity: free));
    }
    return out;
  }

  /// Base units of a product given away on this invoice.
  Dec freeQuantityOf(String productId) =>
      freeIssues.fold(Dec.zero, (sum, f) => f.rule.freeProduct.id == productId ? sum + f.quantity : sum);

  Dec? get grossPreview => _sum((l) => l.grossPreview);
  Dec? get discountPreview => _sum((l) => l.discountPreview);
  Dec? get netPreview => _sum((l) => l.netPreview);

  /// Sum of server tax previews, when every line has one (only with `tax.view`).
  Dec? get taxPreview => lines.isEmpty ? null : _sum((l) => Dec.tryParse(l.tax.value?.taxAmount));

  Dec? _sum(Dec? Function(DraftLine) f) {
    if (lines.isEmpty) return null;
    var total = Dec.zero;
    for (final l in lines) {
      final v = f(l);
      if (v == null) return null;
      total = total + v;
    }
    return total;
  }

  /// Preview of the value deducted for returned goods; unpriced lines count as zero.
  Dec get returnPreview => returns.fold(Dec.zero, (sum, r) => sum + (r.valuePreview ?? Dec.zero));

  /// [total] less the returned goods, never below zero.
  Dec lessReturns(Dec total) => total > returnPreview ? total - returnPreview : Dec.zero;

  List<DraftPayment> get creditPayments => saleType == SaleType.credit ? payments : const [];

  Dec get paidPreview => creditPayments.fold(Dec.zero, (sum, p) => sum + p.amount);

  /// The invoice total less returned goods, or null while lines are still unpriced.
  Dec? get payablePreview {
    final net = netPreview;
    if (net == null) return null;
    final tax = taxPreview;
    return lessReturns(pricesIncludeTax || tax == null ? net : net + tax);
  }

  /// What is left after the payments entered so far, never below zero.
  Dec? get balancePreview {
    final payable = payablePreview;
    if (payable == null) return null;
    return payable > paidPreview ? payable - paidPreview : Dec.zero;
  }

  bool get pricesIncludeTax => lines.any((l) => l.price.value?.pricesIncludeTax == true);

  bool get anyLoading => lines.any((l) => ((l.price.isLoading || l.tiers.isLoading) && !l.hasPriceOverride) || l.discount.isLoading) || credit.isLoading;

  List<String> get problems {
    final out = <String>[];
    if (customer == null) out.add('Select a customer.');
    if (customer != null && !customer!.isActive) out.add('The customer is not active.');
    if (warehouse == null) out.add('Select the warehouse the goods leave from.');
    if (lines.isEmpty) out.add('Add at least one product.');
    if (saleType == SaleType.credit && customer != null && !customer!.isCreditAllowed) {
      out.add('This customer is not allowed credit sales.');
    }
    final cc = credit.value;
    if (saleType == SaleType.credit && cc != null && cc.decision == 'not_allowed') {
      out.add('Credit check: not allowed.');
    }
    if (saleType == SaleType.credit && cc != null && cc.decision == 'requires_override' && !cc.canOverride) {
      out.add('Credit check: the credit limit would be exceeded.');
    }
    for (final l in lines) {
      for (final p in l.problems) {
        out.add('${l.product.code}: $p');
      }
    }
    for (final r in returns) {
      if (r.problem != null) out.add('Return ${r.product.code}: ${r.problem}');
    }
    // Paying more than the invoice is allowed: the server settles the invoice and keeps the
    // excess on the receipt as the customer's credit (see [excessPreview]).
    return out;
  }

  /// Payments entered beyond what the customer owes, kept by the server as customer credit.
  /// Null when there is no excess, or the total is not known yet (unpriced lines, or tax not
  /// previewed on prices that exclude tax). Typical cause: a payment for the full amount was
  /// entered first and a return added afterwards, which lowers the total.
  Dec? get excessPreview {
    final payable = payablePreview;
    if (payable == null || !(pricesIncludeTax || taxPreview != null) || paidPreview <= payable) return null;
    return paidPreview - payable;
  }

  bool get canSubmit => problems.isEmpty && !anyLoading && !submitting;

  InvoiceDraft copyWith({
    Customer? customer,
    Warehouse? warehouse,
    SaleType? saleType,
    List<DraftLine>? lines,
    List<DraftReturn>? returns,
    List<DraftPayment>? payments,
    String? notes,
    Remote<CreditCheck>? credit,
    bool? submitting,
    SubmitOutcome? lastOutcome,
    bool clearOutcome = false,
  }) => InvoiceDraft(
    customer: customer ?? this.customer,
    warehouse: warehouse ?? this.warehouse,
    saleType: saleType ?? this.saleType,
    lines: lines ?? this.lines,
    returns: returns ?? this.returns,
    payments: payments ?? this.payments,
    notes: notes ?? this.notes,
    credit: credit ?? this.credit,
    submitting: submitting ?? this.submitting,
    lastOutcome: clearOutcome ? null : (lastOutcome ?? this.lastOutcome),
  );
}

final invoiceDraftProvider = NotifierProvider.autoDispose<InvoiceDraftController, InvoiceDraft>(InvoiceDraftController.new);

/// Builds a sales invoice on the device. Prices, discount decisions and stock figures come from
/// the backend; a representative holding `sales.prices.override` may type a different unit
/// price, which the server accepts only at or above the minimum price. Submission goes through
/// [InvoiceOutbox].
/// No invoice numbers are left on the phone and there is no connection to get more.
class NoInvoiceNumbersException implements Exception {
  const NoInvoiceNumbersException();

  @override
  String toString() => 'No invoice numbers are left on this phone. Connect to the internet once to get more numbers, then try again.';
}

/// The same sale is already saved on this phone (waiting for the server, or just confirmed).
/// Raised before a number is taken, so nothing is used up by the refusal.
class DuplicateInvoiceException implements Exception {
  const DuplicateInvoiceException(this.entry);

  final OutboxEntry entry;

  @override
  String toString() => 'The same invoice is already saved on this phone.';
}

class InvoiceDraftController extends AutoDisposeNotifier<InvoiceDraft> {
  int _nextKey = 1;

  ProductRepository get _products => ref.read(productRepositoryProvider);

  @override
  InvoiceDraft build() => const InvoiceDraft();

  void setCustomer(Customer customer) {
    final saleType = customer.isCreditAllowed ? state.saleType : SaleType.cash;
    // Money taken from one customer must never move to another.
    final payments = state.customer == null || state.customer!.id == customer.id ? state.payments : const <DraftPayment>[];
    state = state.copyWith(customer: customer, saleType: saleType, payments: payments, credit: const Remote.none());
    // Prices can be customer-specific: refresh every line.
    for (final l in state.lines) {
      _loadPrice(l.key);
    }
    for (final r in state.returns) {
      _loadReturnPrice(r.key);
    }
    _refreshCredit();
  }

  void setWarehouse(Warehouse warehouse) {
    state = state.copyWith(warehouse: warehouse);
    for (final l in state.lines) {
      _loadStock(l.key);
      _reprice(l.key);
    }
  }

  void setSaleType(SaleType type) {
    state = state.copyWith(saleType: type);
    _refreshCredit();
  }

  void setNotes(String notes) => state = state.copyWith(notes: notes);

  void addPayment(DraftPayment payment) => state = state.copyWith(payments: [...state.payments, payment.withKey(_nextKey++)]);

  void removePayment(int key) => state = state.copyWith(payments: state.payments.where((p) => p.key != key).toList());

  void addProduct(Product product) {
    final existing = state.lines.where((l) => l.product.id == product.id).firstOrNull;
    if (existing != null) {
      final q = (existing.quantity ?? Dec.zero) + Dec.fromInt(1);
      updateQuantity(existing.key, quantity(q.toFixed(4)));
      return;
    }
    final line = DraftLine(key: _nextKey++, product: product);
    state = state.copyWith(lines: [...state.lines, line]);
    _loadPrice(line.key);
    _loadStock(line.key);
  }

  void removeLine(int key) {
    state = state.copyWith(lines: state.lines.where((l) => l.key != key).toList());
    _refreshCredit();
  }

  void updateQuantity(int key, String text) {
    _patch(key, (l) => l.copyWith(quantityText: text.trim()));
    _reprice(key);
  }

  void updateDiscount(int key, String text) {
    _patch(key, (l) => l.copyWith(discountPercentText: text.trim()));
    _refreshDiscount(key);
    _refreshTax(key);
    _refreshCredit();
  }

  /// Only for users holding `sales.prices.override`; empty text restores the configured price.
  void updatePrice(int key, String text) {
    if (!ref.read(sessionProvider).can(Perm.pricesOverride)) return;
    _patch(key, (l) => l.copyWith(priceText: text.trim()));
    _refreshDiscount(key);
    _refreshTax(key);
    _refreshCredit();
  }

  void addReturn(Product product) {
    if (state.returns.any((r) => r.product.id == product.id)) return;
    final r = DraftReturn(key: _nextKey++, product: product);
    state = state.copyWith(returns: [...state.returns, r]);
    _loadReturnPrice(r.key);
  }

  void removeReturn(int key) => state = state.copyWith(returns: state.returns.where((r) => r.key != key).toList());

  void updateReturn(int key, {String? quantityText, String? priceText, String? condition}) =>
      _patchReturn(key, (r) => r.copyWith(quantityText: quantityText?.trim(), priceText: priceText?.trim(), condition: condition));

  void _patchReturn(int key, DraftReturn Function(DraftReturn) f) {
    state = state.copyWith(returns: [for (final r in state.returns) r.key == key ? f(r) : r]);
  }

  Future<void> _loadReturnPrice(int key) async {
    final r = state.returns.where((r) => r.key == key).firstOrNull;
    if (r == null) return;
    try {
      final p = await _products.priceLookup(r.product.id, unitId: r.product.invoiceUnit?.id, customerId: state.customer?.id, date: todayColombo());
      _patchReturn(key, (x) => x.copyWith(price: Remote.data(p)));
    } catch (e) {
      // Only the preview is lost: the server prices the return when the invoice is posted.
      _patchReturn(key, (x) => x.copyWith(price: Remote.error(e)));
    }
  }

  DraftLine? _line(int key) => state.lines.where((l) => l.key == key).firstOrNull;

  void _patch(int key, DraftLine Function(DraftLine) f) {
    state = state.copyWith(lines: [for (final l in state.lines) l.key == key ? f(l) : l]);
  }

  Future<void> _loadPrice(int key) async {
    final line = _line(key);
    if (line == null) return;
    _patch(key, (l) => l.copyWith(price: const Remote.loading()));
    try {
      final p = await _products.priceLookup(
        line.product.id,
        unitId: line.product.invoiceUnit?.id,
        customerId: state.customer?.id,
        date: todayColombo(),
      );
      _patch(key, (l) => l.copyWith(price: Remote.data(p)));
      await _reprice(key);
    } catch (e) {
      _patch(key, (l) => l.copyWith(price: Remote.error(e)));
    }
  }

  /// Fetches the batch prices of the current quantity, then everything worked out from them.
  Future<void> _reprice(int key) async {
    await _loadTiers(key);
    await _refreshDiscount(key);
    await _refreshTax(key);
    await _refreshCredit();
  }

  Future<void> _loadTiers(int key) async {
    final line = _line(key);
    final customer = state.customer;
    final warehouse = state.warehouse;
    final unit = line?.product.invoiceUnit;
    final q = line?.quantity;
    if (line == null || customer == null || warehouse == null || unit == null || q == null || !line.product.isStockTracked) return;
    final text = line.quantityText;
    _patch(key, (l) => l.copyWith(tiers: const Remote.loading()));
    Remote<List<PriceTier>> result;
    try {
      result = Remote.data(await _products.priceTiers(
        productId: line.product.id,
        unitId: unit.id,
        warehouseId: warehouse.id,
        customerId: customer.id,
        quantity: q.toFixed(4),
      ));
    } catch (e) {
      // The configured price is shown instead; the server prices the invoice either way.
      result = Remote.error(e);
    }
    // Ignore stale answers when the representative kept typing.
    if (_line(key)?.quantityText == text) _patch(key, (l) => l.copyWith(tiers: result));
  }

  Future<void> _loadStock(int key) async {
    final line = _line(key);
    final warehouse = state.warehouse;
    if (line == null || warehouse == null || !line.product.isStockTracked) return;
    if (!ref.read(sessionProvider).can(Perm.inventoryView)) return;
    _patch(key, (l) => l.copyWith(stock: const Remote.loading()));
    try {
      final s = await _products.stockAt(line.product.id, warehouse.id);
      _patch(key, (l) => l.copyWith(stock: Remote.data(s)));
    } catch (e) {
      _patch(key, (l) => l.copyWith(stock: Remote.error(e)));
    }
  }

  Future<void> _refreshDiscount(int key) async {
    final line = _line(key);
    if (line == null) return;
    final gross = line.grossPreview;
    if (!line.hasDiscount || gross == null || gross.isZero) {
      _patch(key, (l) => l.copyWith(discount: const Remote.none()));
      return;
    }
    final pctText = line.discountPercentText;
    _patch(key, (l) => l.copyWith(discount: const Remote.loading()));
    try {
      final d = await _products.discountCheck(
        productId: line.product.id,
        customerId: state.customer?.id,
        grossAmount: gross.toFixed(2),
        discountPercent: line.discountPercent.toFixed(4),
      );
      // Ignore stale answers when the representative kept typing.
      if (_line(key)?.discountPercentText == pctText) _patch(key, (l) => l.copyWith(discount: Remote.data(d)));
    } catch (e) {
      if (_line(key)?.discountPercentText == pctText) _patch(key, (l) => l.copyWith(discount: Remote.error(e)));
    }
  }

  /// Server tax preview per line, only when the user holds `tax.view`.
  Future<void> _refreshTax(int key) async {
    if (!ref.read(sessionProvider).can(Perm.taxView)) return;
    final line = _line(key);
    final net = line?.netPreview;
    final price = line?.price.value;
    if (line == null || net == null || net.isZero) {
      _patch(key, (l) => l.copyWith(tax: const Remote.none()));
      return;
    }
    _patch(key, (l) => l.copyWith(tax: const Remote.loading()));
    try {
      final t = await _products.taxPreview(productId: line.product.id, amount: net.toFixed(2), amountIncludesTax: price?.pricesIncludeTax ?? false);
      _patch(key, (l) => l.copyWith(tax: Remote.data(t)));
    } catch (e) {
      _patch(key, (l) => l.copyWith(tax: Remote.error(e)));
    }
  }

  Future<void> _refreshCredit() async {
    final customer = state.customer;
    if (customer == null || state.saleType != SaleType.credit) {
      state = state.copyWith(credit: const Remote.none());
      return;
    }
    final amount = (state.netPreview ?? Dec.zero).toFixed(2);
    state = state.copyWith(credit: const Remote.loading());
    try {
      final c = await ref.read(customerRepositoryProvider).creditCheck(customer.id, amount: amount);
      state = state.copyWith(credit: Remote.data(c));
    } catch (e) {
      state = state.copyWith(credit: Remote.error(e));
    }
  }

  /// The exact `sales_invoice` payload of `SalesInvoiceSyncHandler::rules()`.
  Map<String, dynamic> buildPayload({double? latitude, double? longitude}) {
    final d = state;
    return {
      'customer_id': d.customer!.id,
      'warehouse_id': d.warehouse!.id,
      'sale_type': d.saleType.name,
      'invoice_date': todayColombo(),
      if (latitude != null && longitude != null) 'latitude': double.parse(latitude.toStringAsFixed(7)),
      if (latitude != null && longitude != null) 'longitude': double.parse(longitude.toStringAsFixed(7)),
      if (d.notes.trim().isNotEmpty) 'notes': d.notes.trim(),
      'items': [
        // One item per batch price, so the server charges exactly what is printed here.
        for (final l in d.lines)
          for (final part in [
            if (l.batchTiers.isEmpty)
              (quantity: l.quantity!, price: l.hasPriceOverride ? l.overridePrice : null)
            else
              for (final t in l.batchTiers) (quantity: t.quantity, price: t.price),
          ])
            {
              'product_id': l.product.id,
              'unit_code': l.product.invoiceUnit?.code,
              'quantity': part.quantity.toFixed(4),
              if (l.hasDiscount) 'discount_percent': l.discountPercent.toFixed(4),
              if (part.price != null) 'unit_price': part.price!.toFixed(4),
              'is_free_issue': false,
            },
        // Sent exactly as printed; the server checks them against the paid lines.
        for (final f in d.freeIssues)
          {
            'product_id': f.rule.freeProduct.id,
            'unit_code': f.rule.freeUnitCode,
            'quantity': f.quantity.toFixed(4),
            'is_free_issue': true,
            'free_issue_scheme_code': f.rule.code,
          },
      ],
      if (d.creditPayments.isNotEmpty)
        'payments': [
          for (final p in d.creditPayments)
            {
              'payment_method_code': p.method.code,
              'cash_bank_account_id': p.account.id,
              'amount': p.amount.toFixed(2),
              if (p.reference.isNotEmpty) 'reference': p.reference,
              if (p.chequeDate != null) 'cheque_date': p.chequeDate,
            },
        ],
      if (d.returns.isNotEmpty)
        'returns': [
          for (final r in d.returns)
            {
              'product_id': r.product.id,
              'unit_code': r.product.invoiceUnit?.code,
              'quantity': r.quantity!.toFixed(4),
              if (r.priceText.isNotEmpty) 'unit_price': r.unitPrice!.toFixed(4),
              'stock_condition': r.condition,
            },
        ],
    };
  }

  /// The next of this representative's reserved invoice numbers. Asks the server for more when the
  /// phone is running low and a connection exists; with none left and no connection, billing stops
  /// rather than printing an invoice without a number.
  Future<String?> _takeInvoiceNumber() async {
    final session = ref.read(sessionProvider);
    if (!canUseInvoiceNumbers(session)) return null;
    final numbers = ref.read(invoiceNumbersProvider);
    final offline = ref.read(syncCoordinatorProvider).offline;
    if (!offline) await numbers.topUp();
    final number = await numbers.take();
    if (number == null && offline) throw const NoInvoiceNumbersException();
    return number;
  }

  /// Everything the phone needs to print this invoice without the server: the lines, prices and
  /// totals shown on screen. Tax is included only when the server previewed it.
  Map<String, dynamic> _receiptSnapshot(String? number, String date) {
    final d = state;
    final tax = d.taxPreview;
    final includesTax = d.pricesIncludeTax;
    final net = d.netPreview ?? Dec.zero;
    return {
      'invoice_number': number,
      'invoice_date': date,
      'sale_type': d.saleType.name,
      'customer_name': d.customer!.name,
      'customer_code': d.customer!.code,
      'representative_name': ref.read(sessionProvider).user?.name,
      'notes': d.notes.trim().isEmpty ? null : d.notes.trim(),
      'prices_include_tax': includesTax,
      'gross_total': d.grossPreview?.toFixed(2),
      'discount_total': d.discountPreview?.toFixed(2),
      'tax_total': tax?.toFixed(2),
      'grand_total': (includesTax || tax == null ? net : net + tax).toFixed(2),
      if (d.returns.isNotEmpty) 'return_total': d.returnPreview.toFixed(2),
      if (d.returns.isNotEmpty)
        'returns': [
          for (final r in d.returns)
            {
              'product_code': r.product.code,
              'product_name': r.product.name,
              'quantity': r.quantity?.toFixed(4),
              'unit_price': r.unitPrice?.toFixed(2),
              'line_total': r.valuePreview?.toFixed(2),
            },
        ],
      if (d.creditPayments.isNotEmpty)
        'payments': [
          for (final p in d.creditPayments)
            {
              'method': p.method.name,
              'amount': p.amount.toFixed(2),
              if (p.reference.isNotEmpty) 'reference': p.reference,
              if (p.chequeDate != null) 'cheque_date': p.chequeDate,
            },
        ],
      'lines': [
        for (final l in d.lines) ..._receiptLines(l),
        for (final f in d.freeIssues)
          {
            'code': f.rule.freeProduct.code,
            'name': f.rule.freeProduct.name,
            'quantity': f.quantity.toFixed(4),
            'unit_price': '0.00',
            'discount_amount': '0.00',
            'line_total': '0.00',
            'is_free_issue': true,
          },
      ],
    };
  }

  /// A line split over batch prices prints once per price; the last part takes what rounding
  /// leaves of the discount.
  List<Map<String, dynamic>> _receiptLines(DraftLine l) {
    final tiers = l.batchTiers;
    final parts = tiers.length < 2
        ? [(quantity: l.quantity, price: l.unitPrice, gross: l.grossPreview)]
        : [for (final t in tiers) (quantity: t.quantity, price: t.price, gross: (t.price * t.quantity).round(2))];
    var discountLeft = l.discountPreview;
    return [
      for (var i = 0; i < parts.length; i++)
        () {
          final gross = parts[i].gross;
          final discount = i == parts.length - 1 || gross == null ? discountLeft : gross.percent(l.discountPercent).round(2);
          if (discount != null) discountLeft = discountLeft == null ? null : discountLeft! - discount;
          return <String, dynamic>{
            'code': l.product.code,
            'name': l.product.name,
            'quantity': parts[i].quantity?.toFixed(4),
            'unit_price': parts[i].price?.toFixed(2),
            'discount_amount': discount?.toFixed(2),
            'line_total': gross == null || discount == null ? null : (gross - discount).toFixed(2),
          };
        }(),
    ];
  }

  /// Saves the invoice to the outbox and sends it once. Guarded against double taps.
  ///
  /// Throws [DuplicateInvoiceException] when the same sale is already saved on this phone, unless
  /// [allowDuplicate] says the representative confirmed it is a second, separate sale.
  Future<SubmitOutcome?> submit({bool allowDuplicate = false}) async {
    if (state.submitting || !state.canSubmit) return null;
    state = state.copyWith(submitting: true, clearOutcome: true);
    try {
      final fix = ref.read(trackingProvider).recentFix;
      final payload = buildPayload(latitude: fix?.latitude, longitude: fix?.longitude);
      if (!allowDuplicate) {
        final similar = await ref.read(invoiceOutboxProvider).findSimilar(payload);
        if (similar != null) throw DuplicateInvoiceException(similar);
      }
      final number = await _takeInvoiceNumber();
      if (number != null) payload['invoice_number'] = number;
      final outbox = ref.read(invoiceOutboxProvider);
      // What the customer owes for this sale before payments: the net less returned goods.
      final owed = state.netPreview == null ? null : state.lessReturns(state.netPreview!).toFixed(2);
      final entry = await outbox.enqueue(
        payload: payload,
        summary: {
          'customer_name': state.customer!.name,
          'customer_code': state.customer!.code,
          'warehouse': state.warehouse!.name,
          'sale_type': state.saleType.name,
          'line_count': state.lines.length,
          'net_preview': state.netPreview?.toFixed(2),
          // Read again when a fresh snapshot is taken while this invoice still waits.
          'owed_preview': owed,
          'receipt': _receiptSnapshot(number, payload['invoice_date'] as String),
        },
      );
      // With no network the invoice simply stays saved on the phone; the coordinator sends it
      // when the connection returns, so the representative is not kept waiting for a timeout.
      final outcome = ref.read(syncCoordinatorProvider).offline
          ? SubmitOutcome(entry: entry)
          : await outbox.send(entry.clientTransactionId);
      if (outcome.unconfirmed) {
        // Keep the saved stock and credit balance in step with what was sold on this phone.
        await ref.read(snapshotStoreProvider).applyOfflineInvoice(payload, netTotal: owed);
      }
      state = state.copyWith(submitting: false, lastOutcome: outcome);
      return outcome;
    } catch (e) {
      state = state.copyWith(submitting: false);
      rethrow;
    }
  }
}
