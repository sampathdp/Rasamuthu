import '../../../core/utils/decimal.dart';
import '../../../core/utils/json.dart';

class CustomerAddress {
  const CustomerAddress({this.type, this.line1, this.line2, this.city, this.district, this.province, this.postalCode, this.isDefault = false});

  final String? type;
  final String? line1;
  final String? line2;
  final String? city;
  final String? district;
  final String? province;
  final String? postalCode;
  final bool isDefault;

  factory CustomerAddress.fromJson(Map<String, dynamic> j) => CustomerAddress(
        type: asString(j['address_type']),
        line1: asString(j['line1']),
        line2: asString(j['line2']),
        city: asString(j['city']),
        district: asString(j['district']),
        province: asString(j['province']),
        postalCode: asString(j['postal_code']),
        isDefault: asBool(j['is_default']),
      );

  String get formatted => [line1, line2, city, district, province, postalCode]
      .where((e) => e != null && e.trim().isNotEmpty)
      .join(', ');
}

class CustomerContact {
  const CustomerContact({this.name, this.designation, this.phone, this.mobile, this.email, this.isPrimary = false});

  final String? name;
  final String? designation;
  final String? phone;
  final String? mobile;
  final String? email;
  final bool isPrimary;

  factory CustomerContact.fromJson(Map<String, dynamic> j) => CustomerContact(
        name: asString(j['name']),
        designation: asString(j['designation']),
        phone: asString(j['phone']),
        mobile: asString(j['mobile']),
        email: asString(j['email']),
        isPrimary: asBool(j['is_primary']),
      );
}

/// `CustomerResource` from the backend.
class Customer {
  const Customer({
    required this.id,
    required this.code,
    required this.name,
    this.businessName,
    this.status = 'active',
    this.branch,
    this.category,
    this.salesRoute,
    this.salesRepresentative,
    this.priceList,
    this.taxCategory,
    this.phone,
    this.email,
    this.latitude,
    this.longitude,
    this.isCreditAllowed = false,
    this.creditLimit,
    this.creditDays,
    this.paymentTerm,
    this.vatNumber,
    this.notes,
    this.contacts = const [],
    this.addresses = const [],
    this.unsent = false,
  });

  final String id;
  final String code;
  final String name;
  final String? businessName;
  final String status;
  final Ref? branch;
  final Ref? category;
  final Ref? salesRoute;
  final Ref? salesRepresentative;
  final Ref? priceList;
  final Ref? taxCategory;
  final String? phone;
  final String? email;
  final String? latitude;
  final String? longitude;
  final bool isCreditAllowed;
  final String? creditLimit;
  final int? creditDays;
  final Ref? paymentTerm;
  final String? vatNumber;
  final String? notes;
  final List<CustomerContact> contacts;
  final List<CustomerAddress> addresses;

  /// Added on this phone and, as far as this copy knows, not yet confirmed by the server.
  final bool unsent;

  bool get isActive => status == 'active';
  bool get hasCoordinates => latitude != null && longitude != null;

  CustomerAddress? get primaryAddress {
    if (addresses.isEmpty) return null;
    return addresses.firstWhere((a) => a.isDefault, orElse: () => addresses.first);
  }

  String? get displayPhone {
    if (phone != null && phone!.isNotEmpty) return phone;
    for (final c in contacts) {
      if (c.mobile != null && c.mobile!.isNotEmpty) return c.mobile;
      if (c.phone != null && c.phone!.isNotEmpty) return c.phone;
    }
    return null;
  }

  factory Customer.fromJson(Map<String, dynamic> j) {
    final credit = asMap(j['credit']) ?? const {};
    return Customer(
      id: asString(j['id']) ?? '',
      code: asString(j['code']) ?? '',
      name: asString(j['name']) ?? '',
      businessName: asString(j['business_name']),
      status: asString(j['status']) ?? 'active',
      branch: Ref.fromJson(j['branch']),
      category: Ref.fromJson(j['category']),
      salesRoute: Ref.fromJson(j['sales_route']),
      salesRepresentative: Ref.fromJson(j['sales_representative']),
      priceList: Ref.fromJson(j['price_list']),
      taxCategory: Ref.fromJson(j['tax_category']),
      phone: asString(j['phone']),
      email: asString(j['email']),
      latitude: asString(j['latitude']),
      longitude: asString(j['longitude']),
      isCreditAllowed: asBool(credit['is_credit_allowed']),
      creditLimit: asString(credit['credit_limit']),
      creditDays: asInt(credit['credit_days']),
      paymentTerm: Ref.fromJson(credit['payment_term']),
      vatNumber: asString(j['vat_registration_number']),
      notes: asString(j['notes']),
      contacts: asMapList(j['contacts']).map(CustomerContact.fromJson).toList(),
      addresses: asMapList(j['addresses']).map(CustomerAddress.fromJson).toList(),
      unsent: asBool(j['unsent']),
    );
  }
}

/// `GET customers/{id}/transactions`.
class CustomerSummary {
  const CustomerSummary({
    required this.outstandingBalance,
    required this.invoiceCount,
    required this.openInvoiceCount,
    required this.receiptCount,
    this.lastInvoiceNumber,
    this.lastInvoiceDate,
    this.lastReceiptNumber,
    this.lastReceiptDate,
    this.lastReceiptAmount,
    this.openingBalance,
    this.openingOutstanding,
    this.openingDate,
    this.openingBalanceEditable = false,
  });

  /// Signed amount; null while no opening balance has been entered.
  final String? openingBalance;

  /// What is still open of a debit opening balance: the amount less what receipts have paid of it.
  final String? openingOutstanding;

  /// The date (YYYY-MM-DD) the opening balance is outstanding since.
  final String? openingDate;

  /// Whether the server still allows an entered opening balance to be corrected.
  final bool openingBalanceEditable;
  final String? outstandingBalance;
  final int invoiceCount;
  final int openInvoiceCount;
  final int receiptCount;
  final String? lastInvoiceNumber;
  final String? lastInvoiceDate;
  final String? lastReceiptNumber;
  final String? lastReceiptDate;
  final String? lastReceiptAmount;

  factory CustomerSummary.fromJson(Map<String, dynamic> j) {
    final li = asMap(j['last_invoice']);
    final lr = asMap(j['last_receipt']);
    return CustomerSummary(
      openingBalance: asString(asMap(j['opening_balance'])?['amount']),
      openingOutstanding: asString(asMap(j['opening_balance'])?['outstanding']),
      openingDate: asString(asMap(j['opening_balance'])?['date']),
      openingBalanceEditable: asMap(j['opening_balance'])?['editable'] == true,
      outstandingBalance: asString(j['outstanding_balance']),
      invoiceCount: asInt(j['invoice_count']) ?? 0,
      openInvoiceCount: asInt(j['open_invoice_count']) ?? 0,
      receiptCount: asInt(j['receipt_count']) ?? 0,
      lastInvoiceNumber: asString(li?['invoice_number']),
      lastInvoiceDate: asString(li?['invoice_date']),
      lastReceiptNumber: asString(lr?['receipt_number']),
      lastReceiptDate: asString(lr?['receipt_date']),
      lastReceiptAmount: asString(lr?['total_amount']),
    );
  }
}

/// `GET master-data/customers/outstanding-summary`.
class OutstandingSummary {
  const OutstandingSummary({required this.total, required this.customerCount});

  final Dec total;

  /// Customers who owe money.
  final int customerCount;

  factory OutstandingSummary.fromJson(Map<String, dynamic> j) => OutstandingSummary(
        total: Dec.parse(asString(j['outstanding_balance'])),
        customerCount: asInt(j['customer_count']) ?? 0,
      );
}

/// `GET commercial/customers/{id}/credit-check`.
class CreditCheck {
  const CreditCheck({
    required this.decision,
    required this.isCreditAllowed,
    this.creditLimit,
    this.creditDays,
    this.outstandingBalance,
    this.exposure,
    this.availableCredit,
    this.canOverride = false,
    this.warnings = const [],
  });

  /// `allowed`, `requires_override` or `not_allowed`.
  final String decision;
  final bool isCreditAllowed;
  final String? creditLimit;
  final int? creditDays;
  final String? outstandingBalance;
  final String? exposure;
  final String? availableCredit;
  final bool canOverride;
  final List<String> warnings;

  factory CreditCheck.fromJson(Map<String, dynamic> j) => CreditCheck(
        decision: asString(j['decision']) ?? 'unknown',
        isCreditAllowed: asBool(j['is_credit_allowed']),
        creditLimit: asString(j['credit_limit']),
        creditDays: asInt(j['credit_days']),
        outstandingBalance: asString(j['outstanding_balance']),
        exposure: asString(j['exposure']),
        availableCredit: asString(j['available_credit']),
        canOverride: asBool(j['can_override']),
        warnings: asMapList(j['warnings']).map((w) => asString(w['message']) ?? asString(w['code']) ?? '').toList(),
      );
}
