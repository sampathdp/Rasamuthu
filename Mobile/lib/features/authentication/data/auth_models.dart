import '../../../core/utils/json.dart';

/// The signed-in user as returned by `UserResource`.
class AppUser {
  const AppUser({
    required this.id,
    required this.name,
    required this.username,
    this.email,
    this.phone,
    this.status,
    this.roles = const [],
    this.mustChangePassword = false,
    this.lastLoginAt,
  });

  final String id;
  final String name;
  final String username;
  final String? email;
  final String? phone;
  final String? status;
  final List<String> roles;
  final bool mustChangePassword;
  final String? lastLoginAt;

  factory AppUser.fromJson(Map<String, dynamic> j) => AppUser(
        id: asString(j['id']) ?? '',
        name: asString(j['name']) ?? '',
        username: asString(j['username']) ?? '',
        email: asString(j['email']),
        phone: asString(j['phone']),
        status: asString(j['status']),
        roles: (j['roles'] is List) ? (j['roles'] as List).map((e) => e.toString()).toList() : const [],
        mustChangePassword: asBool(j['must_change_password']),
        lastLoginAt: asString(j['last_login_at']),
      );

  /// Same keys as [AppUser.fromJson], for the profile saved on the phone.
  Map<String, dynamic> toJson() => {
        'id': id,
        'name': name,
        'username': username,
        'email': email,
        'phone': phone,
        'status': status,
        'roles': roles,
        'must_change_password': mustChangePassword,
        'last_login_at': lastLoginAt,
      };

  String get initials {
    final parts = name.trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty).toList();
    if (parts.isEmpty) return '?';
    if (parts.length == 1) return parts.first[0].toUpperCase();
    return (parts.first[0] + parts.last[0]).toUpperCase();
  }
}

/// Device approval state from `POST /mobile/devices`.
enum DeviceApproval { unknown, pending, active, blocked, retired, notPermitted, error }

DeviceApproval deviceApprovalFrom(String? status) => switch (status) {
      'pending' => DeviceApproval.pending,
      'active' => DeviceApproval.active,
      'blocked' => DeviceApproval.blocked,
      'retired' => DeviceApproval.retired,
      _ => DeviceApproval.unknown,
    };

/// Permission codes the app checks (from `PermissionRegistry`).
class Perm {
  static const customersView = 'master_data.customers.view';
  static const customersCreate = 'master_data.customers.create';
  static const customersUpdate = 'master_data.customers.update';
  static const productsView = 'master_data.products.view';
  static const warehousesView = 'master_data.warehouses.view';
  static const pricingView = 'pricing.view';
  static const inventoryView = 'inventory.view';
  static const loadingSheetsConfirm = 'inventory.loading_sheets.confirm';
  static const invoicesView = 'sales.invoices.view';
  static const invoicesCreate = 'sales.invoices.create';
  static const returnsCreate = 'sales.returns.create';
  static const pricesOverride = 'sales.prices.override';
  static const receiptsView = 'collections.receipts.view';
  static const receiptsCreate = 'collections.receipts.create';
  static const mobileSync = 'mobile.sync';
  static const taxView = 'tax.view';
  static const gpsView = 'gps.view';
  static const salesReportsView = 'reports.sales.view';
}
