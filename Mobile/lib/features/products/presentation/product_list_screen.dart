import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/paged_list.dart';
import '../data/product_models.dart';
import '../data/product_repository.dart';

class ProductListScreen extends ConsumerStatefulWidget {
  const ProductListScreen({super.key, this.pickMode = false});

  /// When true, tapping returns the product (invoice creation). Only sellable products are listed.
  final bool pickMode;

  @override
  ConsumerState<ProductListScreen> createState() => _ProductListScreenState();
}

class _ProductListScreenState extends ConsumerState<ProductListScreen> {
  String? _categoryId;

  @override
  Widget build(BuildContext context) {
    final repo = ref.watch(productRepositoryProvider);
    final categories = ref.watch(productCategoriesProvider);
    return Scaffold(
      appBar: AppBar(title: Text(widget.pickMode ? 'Add product' : 'Products')),
      body: PagedList<Product>(
        reloadToken: _categoryId,
        searchHint: 'Search name, code or barcode',
        emptyTitle: 'No products found',
        emptyIcon: Icons.inventory_2_outlined,
        fetch: (page, search) => repo.list(
          page: page,
          search: search,
          categoryId: _categoryId,
          sellableOnly: widget.pickMode ? true : null,
        ),
        header: categories.maybeWhen(
          data: (list) => list.isEmpty
              ? null
              : SizedBox(
                  height: 48,
                  child: ListView(
                    scrollDirection: Axis.horizontal,
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
                    children: [
                      Padding(
                        padding: const EdgeInsets.only(right: 8),
                        child: ChoiceChip(
                          label: const Text('All'),
                          selected: _categoryId == null,
                          onSelected: (_) => setState(() => _categoryId = null),
                        ),
                      ),
                      for (final c in list)
                        Padding(
                          padding: const EdgeInsets.only(right: 8),
                          child: ChoiceChip(
                            label: Text(c.name),
                            selected: _categoryId == c.id,
                            onSelected: (_) => setState(() => _categoryId = c.id),
                          ),
                        ),
                    ],
                  ),
                ),
          orElse: () => null,
        ),
        itemBuilder: (context, p) => ProductTile(
          product: p,
          onTap: () => widget.pickMode ? context.pop(p) : context.push('/products/${p.id}'),
        ),
      ),
    );
  }
}

class ProductTile extends StatelessWidget {
  const ProductTile({super.key, required this.product, this.onTap});

  final Product product;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final p = product;
    return Card(
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(children: [
            Container(
              width: 42,
              height: 42,
              decoration: BoxDecoration(color: AppColors.surface3, borderRadius: BorderRadius.circular(12)),
              child: const Icon(Icons.inventory_2_outlined, color: AppColors.fgMuted),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(p.name, maxLines: 2, overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.titleSmall),
                const SizedBox(height: 3),
                Text(
                  [p.code, if (p.invoiceUnit?.code != null) p.invoiceUnit!.code!, if (p.category?.name != null) p.category!.name!]
                      .join('  ·  '),
                  style: const TextStyle(color: AppColors.fgMuted, fontSize: 13),
                ),
              ]),
            ),
            if (!p.isActive) const StatusChip('inactive') else if (!p.isSellable) const StatusChip('not sellable', tone: AppColors.warning),
            const Icon(Icons.chevron_right_rounded, color: AppColors.fgSubtle),
          ]),
        ),
      ),
    );
  }
}
