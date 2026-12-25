import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart' hide Ref;
import 'package:go_router/go_router.dart';
import 'package:latlong2/latlong.dart';

import '../../../core/config/app_config.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/json.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../location/application/tracking_controller.dart';
import '../../location/data/location_platform.dart';
import '../../location/presentation/route_map.dart';
import '../data/customer_models.dart';
import '../data/customer_repository.dart';

/// The saved shop position, or null when none is usable. 0,0 is what an empty import cell or a
/// failed GPS reading leaves behind.
LatLng? customerPosition(Customer c) {
  final lat = double.tryParse(c.latitude ?? '');
  final lng = double.tryParse(c.longitude ?? '');
  if (lat == null || lng == null || !lat.isFinite || !lng.isFinite) return null;
  if (lat.abs() > 90 || lng.abs() > 180 || (lat == 0 && lng == 0)) return null;
  return LatLng(lat, lng);
}

/// Every customer with a saved location, on a map. Offline the pins come from the daily copy;
/// the map background needs a connection.
class CustomerMapScreen extends ConsumerWidget {
  const CustomerMapScreen({super.key, this.initialCustomerId});

  /// Opens zoomed to this customer.
  final String? initialCustomerId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final customers = ref.watch(allCustomersProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Customer map'), actions: [
        IconButton(
          tooltip: 'Refresh',
          icon: const Icon(Icons.refresh_rounded),
          onPressed: () => ref.invalidate(allCustomersProvider),
        ),
      ]),
      body: customers.when(
        loading: () => const LoadingView(label: 'Loading customers…'),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(allCustomersProvider)),
        data: (all) => _CustomerMap(customers: all, initialCustomerId: initialCustomerId),
      ),
    );
  }
}

class _CustomerMap extends ConsumerStatefulWidget {
  const _CustomerMap({required this.customers, this.initialCustomerId});

  final List<Customer> customers;
  final String? initialCustomerId;

  @override
  ConsumerState<_CustomerMap> createState() => _CustomerMapState();
}

class _CustomerMapState extends ConsumerState<_CustomerMap> {
  static const _sriLanka = LatLng(7.8731, 80.7718);
  static const _padding = EdgeInsets.fromLTRB(40, 56, 40, 40);

  final _controller = MapController();
  late String? _selectedId = widget.initialCustomerId;
  String _search = '';
  String? _routeId;
  LatLng? _me;
  bool _locating = false;

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  bool _matches(Customer c) {
    if (_routeId != null && c.salesRoute?.id != _routeId) return false;
    final term = _search.trim().toLowerCase();
    return term.isEmpty ||
        [c.name, c.code, c.businessName, c.displayPhone, c.primaryAddress?.city].any((f) => (f ?? '').toLowerCase().contains(term));
  }

  List<(Customer, LatLng)> _located() => [
        for (final c in widget.customers)
          if (_matches(c))
            if (customerPosition(c) case final at?) (c, at),
      ];

  void _fit() {
    final points = [for (final (_, at) in _located()) at];
    if (points.isNotEmpty) _controller.fitCamera(CameraFit.coordinates(coordinates: points, padding: _padding, maxZoom: 16));
  }

  /// A changed filter shows all its results.
  void _filter(VoidCallback change) {
    setState(() {
      change();
      _selectedId = null;
    });
    _fit();
  }

  void _zoom(double delta) {
    final camera = _controller.camera;
    _controller.move(camera.center, (camera.zoom + delta).clamp(3, 19));
  }

  Future<void> _showMe() async {
    if (_locating) return;
    setState(() => _locating = true);
    final platform = ref.read(locationPlatformProvider);
    LocationFix? fix;
    var problem = 'No GPS signal. Move to an open place and try again.';
    try {
      var access = await platform.check();
      if (access == LocationAccess.denied) access = await platform.requestForeground();
      switch (access) {
        case LocationAccess.servicesDisabled:
          problem = 'Location is turned off on this phone. Turn it on and try again.';
        case LocationAccess.denied || LocationAccess.deniedForever:
          problem = 'The app is not allowed to use the location.';
        default:
          fix = await platform.current();
      }
    } catch (_) {
      // [problem] already says that no position arrived.
    }
    if (!mounted) return;
    setState(() {
      _locating = false;
      if (fix != null) _me = LatLng(fix.latitude, fix.longitude);
    });
    if (fix == null) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(problem)));
    } else {
      _controller.move(_me!, 15);
    }
  }

  @override
  Widget build(BuildContext context) {
    final located = _located();
    final matching = widget.customers.where(_matches).length;
    final selected = located.where((e) => e.$1.id == _selectedId).firstOrNull;
    final routes = <String, Ref>{
      for (final c in widget.customers)
        if (c.salesRoute != null) c.salesRoute!.id: c.salesRoute!,
    }.values.toList()
      ..sort((a, b) => a.label.compareTo(b.label));

    return Column(children: [
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          TextField(
            decoration: const InputDecoration(hintText: 'Search name, code or phone', prefixIcon: Icon(Icons.search_rounded), isDense: true),
            onChanged: (v) => _filter(() => _search = v),
          ),
          const SizedBox(height: 8),
          Row(children: [
            Expanded(
              child: DropdownButton<String?>(
                isExpanded: true,
                isDense: true,
                value: routes.any((r) => r.id == _routeId) ? _routeId : null,
                items: [
                  const DropdownMenuItem(value: null, child: Text('All routes')),
                  for (final r in routes) DropdownMenuItem(value: r.id, child: Text(r.label, overflow: TextOverflow.ellipsis)),
                ],
                onChanged: (v) => _filter(() => _routeId = v),
              ),
            ),
            const SizedBox(width: 12),
            Text('${located.length} of $matching marked', style: const TextStyle(color: AppColors.fgMuted, fontSize: 13)),
          ]),
        ]),
      ),
      Expanded(
        child: Stack(children: [
          FlutterMap(
            mapController: _controller,
            options: MapOptions(
              initialCenter: selected?.$2 ?? _sriLanka,
              initialZoom: selected != null ? 16 : 7.5,
              initialCameraFit: selected == null && located.isNotEmpty
                  ? CameraFit.coordinates(coordinates: [for (final (_, at) in located) at], padding: _padding, maxZoom: 16)
                  : null,
              minZoom: 3,
              maxZoom: 19,
              onTap: (_, _) => setState(() => _selectedId = null),
            ),
            children: [
              TileLayer(urlTemplate: AppConfig.mapTileUrl, userAgentPackageName: 'lk.codeplay.rasamuthu_erp_mobile'),
              MarkerLayer(markers: [
                for (final (c, at) in located)
                  if (c.id != _selectedId) _pin(c, at),
                if (_me != null)
                  Marker(
                    point: _me!,
                    width: 44,
                    height: 44,
                    child: const DirectionMarker(angleDegrees: 0, showArrow: false, stationary: false),
                  ),
                // Last, so it is drawn above the others.
                if (selected != null) _pin(selected.$1, selected.$2, selected: true),
              ]),
              SimpleAttributionLayer.singleLink(text: '© OpenStreetMap contributors'),
            ],
          ),
          Positioned(
            right: 8,
            top: 8,
            child: Column(children: [
              MapButton(icon: Icons.add, label: 'Zoom in', onTap: () => _zoom(1)),
              const SizedBox(height: 6),
              MapButton(icon: Icons.remove, label: 'Zoom out', onTap: () => _zoom(-1)),
              const SizedBox(height: 6),
              MapButton(icon: _locating ? Icons.hourglass_top_rounded : Icons.my_location_rounded, label: 'Show my location', onTap: _showMe),
              const SizedBox(height: 6),
              MapButton(icon: Icons.fit_screen_rounded, label: 'Show all customers', onTap: _fit),
            ]),
          ),
          if (located.isEmpty)
            const Positioned(
              left: 16,
              right: 60,
              top: 8,
              child: Notice(message: 'No customer here has a saved location.', tone: NoticeTone.info),
            ),
        ]),
      ),
      if (selected != null)
        SafeArea(
          top: false,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(12, 8, 12, 8),
            child: _SelectedCustomer(customer: selected.$1),
          ),
        ),
    ]);
  }

  Marker _pin(Customer c, LatLng at, {bool selected = false}) {
    final size = selected ? 48.0 : 36.0;
    return Marker(
      key: ValueKey('pin-${c.id}'),
      point: at,
      width: size,
      height: size,
      // The tip of the pin, not its middle, is the position.
      alignment: Alignment.topCenter,
      child: Semantics(
        button: true,
        label: c.name,
        child: GestureDetector(
          onTap: () => setState(() => _selectedId = c.id),
          child: Icon(
            Icons.location_on,
            size: size,
            color: selected ? AppColors.danger : (c.isActive ? AppColors.accent : AppColors.fgSubtle),
            shadows: const [Shadow(color: Colors.white, blurRadius: 3), Shadow(color: Colors.black38, blurRadius: 4, offset: Offset(0, 1))],
          ),
        ),
      ),
    );
  }
}

class _SelectedCustomer extends StatelessWidget {
  const _SelectedCustomer({required this.customer});

  final Customer customer;

  @override
  Widget build(BuildContext context) {
    final c = customer;
    final address = c.primaryAddress?.formatted ?? '';
    return SectionCard(
      padding: const EdgeInsets.all(14),
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(c.name, maxLines: 1, overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.titleSmall),
            const SizedBox(height: 3),
            Text([c.code, ?c.displayPhone].join('  ·  '), style: const TextStyle(color: AppColors.fgMuted, fontSize: 13)),
            if (address.isNotEmpty)
              Text(address, maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(color: AppColors.fgSubtle, fontSize: 12.5)),
          ]),
        ),
        const SizedBox(width: 12),
        FilledButton(onPressed: () => context.push('/customers/${c.id}'), child: const Text('Open')),
      ]),
    );
  }
}
