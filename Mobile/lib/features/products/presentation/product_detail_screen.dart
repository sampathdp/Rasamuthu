import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../data/product_models.dart';
import '../data/product_repository.dart';

class ProductDetailScreen extends ConsumerWidget {
  const ProductDetailScreen({super.key, required this.productId});

  final String productId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final product = ref.watch(productProvider(productId));
    final session = ref.watch(sessionProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Product')),
      body: product.when(
        loading: () => const LoadingView(),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(productProvider(productId))),
        data: (p) => RefreshIndicator(
          onRefresh: () async {
            ref.invalidate(productProvider(productId));
            ref.invalidate(productStockProvider(productId));
            ref.invalidate(productPriceProvider(productId));
            ref.invalidate(productEligibilityProvider(productId));
          },
          child: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
            SectionCard(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(p.name, style: Theme.of(context).textTheme.titleLarge),
                const SizedBox(height: 6),
                Wrap(spacing: 8, runSpacing: 6, children: [
                  Text(p.code, style: const TextStyle(fontWeight: FontWeight.w600, color: AppColors.fgMuted)),
                  StatusChip(p.status),
                  if (!p.isSellable) const StatusChip('not sellable', tone: AppColors.warning),
                ]),
                if (p.description != null && p.description!.isNotEmpty) ...[
                  const SizedBox(height: 10),
                  Text(p.description!, style: const TextStyle(color: AppColors.fgMuted)),
                ],
                const SizedBox(height: 10),
                InfoRow('Category', p.category?.name),
                InfoRow('Sales unit', p.invoiceUnit?.label),
                InfoRow('Base unit', p.baseUnit?.label),
                InfoRow('Barcode', p.barcode),
                InfoRow('Tax category', p.taxCategory?.label),
              ]),
            ),
            const SizedBox(height: 12),
            if (session.can(Perm.pricingView)) ...[
              _PriceCard(productId: p.id),
              const SizedBox(height: 12),
            ],
            if (session.can(Perm.inventoryView)) _StockCard(product: p),
          ]),
        ),
      ),
    );
  }
}

class _PriceCard extends ConsumerWidget {
  const _PriceCard({required this.productId});

  final String productId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final price = ref.watch(productPriceProvider(productId));
    final eligibility = ref.watch(productEligibilityProvider(productId));
    return SectionCard(
      title: 'Selling price',
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        price.when(
          loading: () => const LinearProgressIndicator(),
          error: (e, _) => e is ApiException && e.code == 'PRICE_AMBIGUOUS'
              ? Notice(tone: NoticeTone.danger, title: 'Ambiguous pricing', message: e.message)
              : ErrorView(error: e, compact: true),
          data: (pl) => !pl.found
              ? const Notice(
                  tone: NoticeTone.warning,
                  title: 'No price configured',
                  message: 'The ERP has no selling price for this product today. It cannot be invoiced.')
              : Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(money(pl.price, currency: pl.currency ?? 'LKR'), style: Theme.of(context).textTheme.headlineSmall),
                  Text(
                    '${pl.pricesIncludeTax ? 'Tax inclusive' : 'Tax exclusive'} · per ${pl.unit?.code ?? 'unit'}',
                    style: const TextStyle(color: AppColors.fgMuted),
                  ),
                  const SizedBox(height: 8),
                  InfoRow('Price list', pl.priceList?.label),
                  if (pl.explanation != null) InfoRow('Rule', pl.explanation),
                  const Text('Customer-specific prices are resolved by the server on the invoice.',
                      style: TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
                ]),
        ),
        const SizedBox(height: 8),
        eligibility.maybeWhen(
          data: (el) => el.canSell
              ? const SizedBox.shrink()
              : Notice(
                  tone: NoticeTone.danger,
                  title: 'Cannot be sold',
                  message: el.blockedBy.map((c) => friendlyMessageFor(c, c)).join(' · '),
                ),
          orElse: () => const SizedBox.shrink(),
        ),
      ]),
    );
  }
}

class _StockCard extends ConsumerWidget {
  const _StockCard({required this.product});

  final Product product;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final stock = ref.watch(productStockProvider(product.id));
    return SectionCard(
      title: 'Stock by warehouse',
      child: !product.isStockTracked
          ? const Text('This product is not stock tracked.', style: TextStyle(color: AppColors.fgMuted))
          : stock.when(
              loading: () => const LinearProgressIndicator(),
              error: (e, _) => ErrorView(error: e, compact: true),
              data: (rows) => rows.isEmpty
                  ? const Text('No stock recorded in any warehouse.', style: TextStyle(color: AppColors.fgMuted))
                  : Column(children: [
                      for (final StockBalance r in rows)
                        InfoRow(r.warehouseName ?? r.warehouseCode ?? 'Warehouse', '${quantity(r.quantity)} ${r.unit ?? ''}'.trim(),
                            valueColor: (r.quantity ?? '0').startsWith('-') || quantity(r.quantity) == '0' ? AppColors.danger : null),
                    ]),
            ),
    );
  }
}
