import 'dart:io';

import 'package:esc_pos_utils_plus/esc_pos_utils_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:permission_handler/permission_handler.dart' as ph;
import 'package:print_bluetooth_thermal/print_bluetooth_thermal.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../../core/providers.dart';
import '../../../core/utils/json.dart';
import '../data/invoice_models.dart';
import 'receipt_layout.dart';

class PrinterException implements Exception {
  const PrinterException(this.message);

  final String message;

  @override
  String toString() => message;
}

class PairedPrinter {
  const PairedPrinter({required this.name, required this.address});

  final String name;
  final String address;
}

/// Prints receipts on an 80mm ESC/POS printer paired with the phone over Bluetooth.
class ReceiptPrinter {
  static const _addressKey = 'receipt_printer.address';
  static const _nameKey = 'receipt_printer.name';

  /// Blank normal-width columns before every line: without them the first characters are lost
  /// off the left edge of the paper.
  static const leftMargin = 2;

  Future<PairedPrinter?> savedPrinter() async {
    final prefs = await SharedPreferences.getInstance();
    final address = prefs.getString(_addressKey);
    if (address == null) return null;
    return PairedPrinter(name: prefs.getString(_nameKey) ?? address, address: address);
  }

  Future<void> savePrinter(PairedPrinter printer) async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_addressKey, printer.address);
    await prefs.setString(_nameKey, printer.name);
  }

  Future<void> forgetPrinter() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_addressKey);
    await prefs.remove(_nameKey);
  }

  /// Asks for the Android 12+ Bluetooth permissions and checks Bluetooth is on.
  Future<void> ensureReady() async {
    if (Platform.isAndroid) {
      // Scan is needed too: the print plugin calls cancelDiscovery() before connecting, which
      // throws without it, so every connection fails although paired printers are still listed.
      final statuses = (await [ph.Permission.bluetoothConnect, ph.Permission.bluetoothScan].request()).values;
      if (statuses.any((s) => s.isPermanentlyDenied)) {
        throw const PrinterException('Bluetooth permission is blocked. Allow "Nearby devices" for this app in Settings.');
      }
      if (statuses.any((s) => !s.isGranted && !s.isLimited)) {
        throw const PrinterException('Bluetooth permission is needed to print.');
      }
    }
    if (!await PrintBluetoothThermal.bluetoothEnabled) {
      throw const PrinterException('Bluetooth is off. Turn it on and try again.');
    }
  }

  Future<List<PairedPrinter>> pairedPrinters() async {
    await ensureReady();
    final devices = await PrintBluetoothThermal.pairedBluetooths;
    return [for (final d in devices) PairedPrinter(name: d.name.isEmpty ? d.macAdress : d.name, address: d.macAdress)];
  }

  Future<void> print(PairedPrinter printer, List<ReceiptLine> lines) async {
    await ensureReady();
    final bytes = await encode(lines);
    if (await PrintBluetoothThermal.connectionStatus) {
      await PrintBluetoothThermal.disconnect;
    }
    final connected = await PrintBluetoothThermal.connect(macPrinterAddress: printer.address);
    if (!connected) {
      throw PrinterException('Could not connect to ${printer.name}. Check the printer is on and nearby.');
    }
    try {
      final sent = await PrintBluetoothThermal.writeBytes(bytes);
      if (!sent) throw PrinterException('${printer.name} did not accept the receipt. Try again.');
    } finally {
      await PrintBluetoothThermal.disconnect;
    }
  }

  /// ESC/POS bytes for [lines]. Text outside Latin-1 is replaced so the printer never chokes.
  static Future<List<int>> encode(List<ReceiptLine> lines) async {
    final profile = await CapabilityProfile.load();
    final g = Generator(PaperSize.mm80, profile);
    final bytes = <int>[...g.reset()];
    for (final line in lines) {
      final text = line.text.replaceAll(RegExp(r'[^\x20-\x7E]'), '?');
      final style = switch (line.style) {
        ReceiptStyle.normal => const PosStyles(),
        ReceiptStyle.bold => const PosStyles(bold: true),
        ReceiptStyle.banner => const PosStyles(bold: true, reverse: true),
        ReceiptStyle.title => const PosStyles(bold: true, height: PosTextSize.size2, width: PosTextSize.size2),
        ReceiptStyle.big => const PosStyles(bold: true, height: PosTextSize.size2, width: PosTextSize.size2),
      };
      // A double-width space is as wide as two normal ones.
      final doubled = line.style == ReceiptStyle.title || line.style == ReceiptStyle.big;
      final margin = ' ' * (doubled ? leftMargin ~/ 2 : leftMargin);
      bytes.addAll(text.isEmpty ? g.feed(1) : g.text('$margin$text', styles: style));
    }
    bytes
      ..addAll(g.feed(3))
      ..addAll(g.cut());
    return bytes;
  }
}

final receiptPrinterProvider = Provider<ReceiptPrinter>((ref) => ReceiptPrinter());

/// A branch with its own registered name prints as that business; otherwise [company] is used.
ReceiptIssuer issuerFor(SalesInvoice invoice, ReceiptIssuer company) {
  final branch = invoice.branch;
  String? s(String k) {
    final v = asString(branch?[k])?.trim();
    return v == null || v.isEmpty ? null : v;
  }

  final name = s('legal_name');
  if (name == null) return company;
  final address = [s('address_line1'), s('address_line2'), s('city')].whereType<String>().join(', ');
  return ReceiptIssuer(name: name, address: address.isEmpty ? null : address, phone: s('phone'), vatNumber: s('vat_registration_number'));
}

/// Company name and contact details for the receipt header; falls back to the brand name offline.
final receiptIssuerProvider = FutureProvider.autoDispose<ReceiptIssuer>((ref) async {
  try {
    // The daily download names this representative's own business, and works without a connection.
    final saved = await ref.watch(snapshotStoreProvider).map('issuer');
    final c = saved.isNotEmpty ? saved : asMap(await ref.watch(apiClientProvider).getData('master-data/company'));
    if (c == null) return ReceiptIssuer.fallback;
    String? s(String k) {
      final v = asString(c[k])?.trim();
      return v == null || v.isEmpty ? null : v;
    }

    final address = [s('address_line1'), s('address_line2'), s('city')].whereType<String>().join(', ');
    return ReceiptIssuer(
      name: s('trading_name') ?? s('legal_name') ?? ReceiptIssuer.fallback.name,
      address: address.isEmpty ? null : address,
      phone: s('phone'),
      email: s('email'),
      vatNumber: s('vat_registration_number'),
    );
  } catch (_) {
    return ReceiptIssuer.fallback;
  }
});
