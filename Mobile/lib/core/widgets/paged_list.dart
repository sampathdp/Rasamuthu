import 'dart:async';

import 'package:flutter/material.dart';

import '../api/paginated.dart';
import 'state_views.dart';

typedef PageFetcher<T> = Future<Paginated<T>> Function(int page, String search);

/// Infinite list with search debounce, pull-to-refresh, loading, empty and error states.
/// Data access stays in the repository passed through [fetch].
class PagedList<T> extends StatefulWidget {
  const PagedList({
    super.key,
    required this.fetch,
    required this.itemBuilder,
    this.header,
    this.searchHint,
    this.emptyTitle = 'Nothing here yet',
    this.emptyMessage,
    this.emptyIcon = Icons.inbox_outlined,
    this.separator = 10,
    this.reloadToken,
  });

  final PageFetcher<T> fetch;
  final Widget Function(BuildContext, T) itemBuilder;
  final Widget? header;
  final String? searchHint;
  final String emptyTitle;
  final String? emptyMessage;
  final IconData emptyIcon;
  final double separator;

  /// Change this value to force a reload (for example when a filter changes).
  final Object? reloadToken;

  @override
  State<PagedList<T>> createState() => _PagedListState<T>();
}

class _PagedListState<T> extends State<PagedList<T>> {
  final _items = <T>[];
  final _scroll = ScrollController();
  Timer? _debounce;
  String _search = '';
  int _page = 0;
  bool _hasMore = true;
  bool _loading = false;
  Object? _error;
  int _total = 0;
  int _generation = 0;

  @override
  void initState() {
    super.initState();
    _scroll.addListener(() {
      if (_scroll.position.pixels > _scroll.position.maxScrollExtent - 300) _loadMore();
    });
    _reload();
  }

  @override
  void didUpdateWidget(covariant PagedList<T> oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.reloadToken != widget.reloadToken) _reload();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _reload() async {
    _generation++;
    setState(() {
      _items.clear();
      _page = 0;
      _hasMore = true;
      _error = null;
      _loading = false;
    });
    await _loadMore();
  }

  Future<void> _loadMore() async {
    if (_loading || !_hasMore) return;
    final gen = _generation;
    setState(() => _loading = true);
    try {
      final result = await widget.fetch(_page + 1, _search);
      if (!mounted || gen != _generation) return;
      setState(() {
        _items.addAll(result.items);
        _page = result.currentPage;
        _hasMore = result.hasMore;
        _total = result.total;
        _loading = false;
      });
    } catch (e) {
      if (!mounted || gen != _generation) return;
      setState(() {
        _error = e;
        _loading = false;
      });
    }
  }

  void _onSearch(String value) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 400), () {
      _search = value.trim();
      _reload();
    });
  }

  @override
  Widget build(BuildContext context) {
    final children = <Widget>[
      if (widget.header != null) widget.header!,
      if (widget.searchHint != null)
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
          child: _SearchBox(hint: widget.searchHint!, onChanged: _onSearch),
        ),
    ];

    Widget body;
    if (_items.isEmpty && _loading) {
      body = const Padding(padding: EdgeInsets.only(top: 40), child: LoadingView());
    } else if (_items.isEmpty && _error != null) {
      body = ErrorView(error: _error!, onRetry: _reload);
    } else if (_items.isEmpty) {
      body = EmptyView(
        title: _search.isEmpty ? widget.emptyTitle : 'No results for "$_search"',
        message: _search.isEmpty ? widget.emptyMessage : 'Try another name, code or phone number.',
        icon: widget.emptyIcon,
      );
    } else {
      body = const SizedBox.shrink();
    }

    return RefreshIndicator(
      onRefresh: _reload,
      child: CustomScrollView(
        controller: _scroll,
        physics: const AlwaysScrollableScrollPhysics(),
        slivers: [
          SliverList.list(children: children),
          if (_items.isNotEmpty)
            SliverPadding(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 4),
              sliver: SliverToBoxAdapter(
                child: Text('$_total record${_total == 1 ? '' : 's'}',
                    style: Theme.of(context).textTheme.bodySmall?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant)),
              ),
            ),
          if (_items.isEmpty)
            SliverToBoxAdapter(child: body)
          else
            SliverPadding(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
              sliver: SliverList.separated(
                itemCount: _items.length + (_hasMore || _error != null ? 1 : 0),
                separatorBuilder: (_, _) => SizedBox(height: widget.separator),
                itemBuilder: (context, i) {
                  if (i >= _items.length) {
                    if (_error != null) {
                      return ErrorView(error: _error!, onRetry: () {
                        setState(() => _error = null);
                        _loadMore();
                      }, compact: true);
                    }
                    return const Padding(padding: EdgeInsets.all(16), child: Center(child: CircularProgressIndicator(strokeWidth: 2)));
                  }
                  return widget.itemBuilder(context, _items[i]);
                },
              ),
            ),
        ],
      ),
    );
  }
}

class _SearchBox extends StatefulWidget {
  const _SearchBox({required this.hint, required this.onChanged});

  final String hint;
  final ValueChanged<String> onChanged;

  @override
  State<_SearchBox> createState() => _SearchBoxState();
}

class _SearchBoxState extends State<_SearchBox> {
  final _c = TextEditingController();

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => TextField(
        controller: _c,
        textInputAction: TextInputAction.search,
        onChanged: (v) {
          setState(() {});
          widget.onChanged(v);
        },
        decoration: InputDecoration(
          hintText: widget.hint,
          prefixIcon: const Icon(Icons.search_rounded),
          suffixIcon: _c.text.isEmpty
              ? null
              : IconButton(
                  tooltip: 'Clear search',
                  icon: const Icon(Icons.close_rounded),
                  onPressed: () {
                    _c.clear();
                    setState(() {});
                    widget.onChanged('');
                  },
                ),
        ),
      );
}
