/// Small helpers for reading loosely typed JSON safely.
Map<String, dynamic>? asMap(Object? v) => v is Map ? Map<String, dynamic>.from(v) : null;

List<Map<String, dynamic>> asMapList(Object? v) =>
    v is List ? v.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList() : const [];

String? asString(Object? v) {
  if (v == null) return null;
  if (v is String) return v;
  return v.toString();
}

bool asBool(Object? v) => v == true || v == 1 || v == '1' || v == 'true';

int? asInt(Object? v) {
  if (v is int) return v;
  if (v is String) return int.tryParse(v);
  if (v is num) return v.toInt();
  return null;
}

/// A `{id, code, name}` public reference as returned by the backend.
class Ref {
  const Ref({required this.id, this.code, this.name});

  final String id;
  final String? code;
  final String? name;

  static Ref? fromJson(Object? v) {
    final m = asMap(v);
    if (m == null || m['id'] == null) return null;
    return Ref(id: m['id'].toString(), code: asString(m['code']), name: asString(m['name']));
  }

  Map<String, dynamic> toJson() => {'id': id, 'code': code, 'name': name};

  String get label => [if (code != null && code!.isNotEmpty) code, if (name != null && name!.isNotEmpty) name].join(' · ');
}
