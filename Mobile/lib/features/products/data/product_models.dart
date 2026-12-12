import '../../../core/utils/json.dart';

class ProductUnitOption {
  const ProductUnitOption({required this.unit, this.factorToBase, this.isSalesUnit = false});

  final Ref unit;
  final String? factorToBase;
  final bool isSalesUnit;

  factory ProductUnitOption.fromJson(Map<String, dynamic> j) => ProductUnitOption(
        unit: Ref.fromJson(j['unit']) ?? const Ref(id: ''),
        factorToBase: asString(j['factor_to_base']),
        isSalesUnit: asBool(j['is_sales_unit']),
      );
}

/// `ProductResource`. Cost fields returned by the backend are deliberately not mapped.
class Product {
  const Product({
    required this.id,
    required this.code,
    required this.name,
    this.shortName,
    this.barcode,
    this.description,
    this.productType,
    this.category,
    this.baseUnit,
    this.salesUnit,
    this.taxCategory,
    this.isStockTracked = false,
    this.isSellable = false,
    this.status = 'active',
    this.units = const [],
  });

  final String id;
  final String code;
  final String name;
  final String? shortName;
  final String? barcode;
  final String? description;
  final String? productType;
  final Ref? category;
  final Ref? baseUnit;
  final Ref? salesUnit;
  final Ref? taxCategory;
  final bool isStockTracked;
  final bool isSellable;
  final String status;
  final List<ProductUnitOption> units;

  bool get isActive => status == 'active';

  /// Unit used on invoices: the sales unit, else the base unit (same rule as the backend).
  Ref? get invoiceUnit => salesUnit ?? baseUnit;

  factory Product.fromJson(Map<String, dynamic> j) => Product(
        id: asString(j['id']) ?? '',
        code: asString(j['code']) ?? '',
        name: asString(j['name']) ?? '',
        shortName: asString(j['short_name']),
        barcode: asString(j['barcode']),
        description: asString(j['description']),
        productType: asString(j['product_type']),
        category: Ref.fromJson(j['category']),
        baseUnit: Ref.fromJson(j['base_unit']),
        salesUnit: Ref.fromJson(j['sales_unit']),
        taxCategory: Ref.fromJson(j['tax_category']),
        isStockTracked: asBool(j['is_stock_tracked']),
        isSellable: asBool(j['is_sellable']),
        status: asString(j['status']) ?? 'active',
        units: asMapList(j['units']).map(ProductUnitOption.fromJson).toList(),
      );
}

class ProductCategory {
  const ProductCategory({required this.id, required this.name, this.code});

  final String id;
  final String name;
  final String? code;

  factory ProductCategory.fromJson(Map<String, dynamic> j) =>
      ProductCategory(id: asString(j['id']) ?? '', name: asString(j['name']) ?? '', code: asString(j['code']));
}

class Warehouse {
  const Warehouse({
    required this.id,
    required this.code,
    required this.name,
    this.type,
    this.branch,
    this.vehicleRegistration,
    this.isSellableStock = false,
    this.isActive = true,
  });

  final String id;
  final String code;
  final String name;
  final String? type;
  final Ref? branch;
  final String? vehicleRegistration;
  final bool isSellableStock;
  final bool isActive;

  factory Warehouse.fromJson(Map<String, dynamic> j) => Warehouse(
        id: asString(j['id']) ?? '',
        code: asString(j['code']) ?? '',
        name: asString(j['name']) ?? '',
        type: asString(j['warehouse_type']),
        branch: Ref.fromJson(j['branch']),
        vehicleRegistration: asString(asMap(j['vehicle'])?['registration_number']),
        isSellableStock: asBool(j['is_sellable_stock']),
        isActive: j['is_active'] == null ? true : asBool(j['is_active']),
      );
}

/// One row of `GET inventory/balances`. Quantity is in the product's base unit.
class StockBalance {
  const StockBalance({
    required this.productId,
    required this.warehouseId,
    this.warehouseCode,
    this.warehouseName,
    this.productCode,
    this.productName,
    this.unit,
    this.quantity,
    this.updatedAt,
  });

  final String productId;
  final String warehouseId;
  final String? warehouseCode;
  final String? warehouseName;
  final String? productCode;
  final String? productName;
  final String? unit;
  final String? quantity;
  final String? updatedAt;

  factory StockBalance.fromJson(Map<String, dynamic> j) => StockBalance(
        productId: asString(j['product_id']) ?? '',
        warehouseId: asString(j['warehouse_id']) ?? '',
        warehouseCode: asString(j['warehouse_code']),
        warehouseName: asString(j['warehouse_name']),
        productCode: asString(j['product_code']),
        productName: asString(j['product_name']),
        unit: asString(j['unit']),
        quantity: asString(j['quantity']),
        updatedAt: asString(j['updated_at']),
      );
}

/// `GET pricing/price-lookup`. When [found] is false there is no price; nothing is substituted.
class PriceLookup {
  const PriceLookup({
    required this.found,
    this.price,
    this.minimumPrice,
    this.currency,
    this.pricesIncludeTax = false,
    this.priceList,
    this.unit,
    this.rule,
    this.explanation,
  });

  final bool found;
  final String? price;
  final String? minimumPrice;
  final String? currency;
  final bool pricesIncludeTax;
  final Ref? priceList;
  final Ref? unit;
  final String? rule;
  final String? explanation;

  factory PriceLookup.fromJson(Map<String, dynamic> j) {
    final p = asMap(j['price']);
    return PriceLookup(
      found: asBool(j['found']) && p != null,
      price: asString(p?['price']),
      minimumPrice: asString(p?['minimum_price']),
      currency: asString(p?['currency_code']),
      pricesIncludeTax: asBool(p?['prices_include_tax']),
      priceList: Ref.fromJson(j['price_list']),
      unit: Ref.fromJson(j['unit']),
      rule: asString(j['rule']),
      explanation: asString(j['explanation']),
    );
  }
}

/// `GET commercial/products/{id}/eligibility`.
class ProductEligibility {
  const ProductEligibility({required this.canSell, this.blockedBy = const [], this.taxCategory, this.warnings = const []});

  final bool canSell;
  final List<String> blockedBy;
  final Ref? taxCategory;
  final List<String> warnings;

  factory ProductEligibility.fromJson(Map<String, dynamic> j) => ProductEligibility(
        canSell: asBool(j['can_sell']),
        blockedBy: (j['sale_blocked_by'] is List) ? (j['sale_blocked_by'] as List).map((e) => e.toString()).toList() : const [],
        taxCategory: Ref.fromJson(j['tax_category']),
        warnings: (j['warnings'] is List) ? (j['warnings'] as List).map((e) => e.toString()).toList() : const [],
      );
}

/// `POST pricing/discount-check`.
class DiscountCheck {
  const DiscountCheck({
    required this.withinLimits,
    required this.limitsConfigured,
    this.discountAmount,
    this.discountPercent,
    this.canOverride = false,
    this.maxPercent,
    this.maxAmount,
  });

  final bool withinLimits;
  final bool limitsConfigured;
  final String? discountAmount;
  final String? discountPercent;
  final bool canOverride;
  final String? maxPercent;
  final String? maxAmount;

  factory DiscountCheck.fromJson(Map<String, dynamic> j) {
    final limits = asMapList(j['applicable_limits']);
    return DiscountCheck(
      withinLimits: asBool(j['within_limits']),
      limitsConfigured: asBool(j['limits_configured']),
      discountAmount: asString(j['discount_amount']),
      discountPercent: asString(j['discount_percent']),
      canOverride: asBool(j['can_override']),
      maxPercent: limits.isEmpty ? null : asString(limits.first['max_discount_percent']),
      maxAmount: limits.isEmpty ? null : asString(limits.first['max_discount_amount']),
    );
  }
}

/// `POST tax/calculate` (only for users with `tax.view`).
class TaxPreview {
  const TaxPreview({this.status, this.netAmount, this.taxAmount, this.grossAmount, this.components = const []});

  final String? status;
  final String? netAmount;
  final String? taxAmount;
  final String? grossAmount;
  final List<({String label, String? rate, String? amount})> components;

  factory TaxPreview.fromJson(Map<String, dynamic> j) => TaxPreview(
        status: asString(j['status']),
        netAmount: asString(j['net_amount']),
        taxAmount: asString(j['tax_amount']),
        grossAmount: asString(j['gross_amount']),
        components: asMapList(j['components'])
            .map((c) => (
                  label: asString(asMap(c['tax_type'])?['code']) ?? asString(asMap(c['tax_type'])?['name']) ?? 'Tax',
                  rate: asString(c['rate']),
                  amount: asString(c['tax_amount']),
                ))
            .toList(),
      );
}
