import 'package:flutter/material.dart';

import 'receipt_layout.dart';

/// Shows [lines] as they will come out of the printer. Returns true when the user asks to print.
Future<bool> showReceiptPreview(BuildContext context, {required String title, required List<ReceiptLine> lines}) async {
  final print = await Navigator.of(context, rootNavigator: true).push<bool>(
    MaterialPageRoute(
      fullscreenDialog: true,
      builder: (_) => ReceiptPreviewScreen(title: title, lines: lines),
    ),
  );
  return print ?? false;
}

class ReceiptPreviewScreen extends StatelessWidget {
  const ReceiptPreviewScreen({super.key, required this.title, required this.lines});

  final String title;
  final List<ReceiptLine> lines;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text(title)),
    body: SingleChildScrollView(
      padding: const EdgeInsets.all(16),
      child: ColoredBox(
        color: Colors.white,
        child: Padding(
          padding: const EdgeInsets.all(12),
          // Every line is already padded to the paper width, so scaling the block keeps the columns.
          child: FittedBox(
            fit: BoxFit.fitWidth,
            child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [for (final l in lines) _line(l)]),
          ),
        ),
      ),
    ),
    bottomNavigationBar: SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
        child: FilledButton.icon(
          onPressed: () => Navigator.of(context).pop(true),
          icon: const Icon(Icons.print_rounded),
          label: const Text('Print'),
        ),
      ),
    ),
  );

  Widget _line(ReceiptLine l) {
    final doubled = l.style == ReceiptStyle.title || l.style == ReceiptStyle.big;
    final banner = l.style == ReceiptStyle.banner;
    return Text(
      l.text.isEmpty ? ' ' : l.text,
      softWrap: false,
      textScaler: TextScaler.noScaling,
      style: TextStyle(
        fontFamily: 'monospace',
        fontSize: doubled ? 24 : 12,
        height: 1.3,
        fontWeight: l.style == ReceiptStyle.normal ? FontWeight.normal : FontWeight.bold,
        color: banner ? Colors.white : Colors.black,
        backgroundColor: banner ? Colors.black : null,
      ),
    );
  }
}
