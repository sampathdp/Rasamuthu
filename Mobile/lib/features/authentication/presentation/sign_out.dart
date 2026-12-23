import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../collections/data/collection_repository.dart';
import '../../invoices/data/invoice_outbox.dart';

/// Confirms signing out, warning about customers, invoices, collections and returns the office has not
/// received: after sign-out they are sent only when the same user signs in on this phone again.
///
/// [note] is added to the message. With nothing unreceived, [always] decides whether to ask at all.
Future<bool> confirmSignOut(BuildContext context, WidgetRef ref, {String? note, bool always = true}) async {
  final waiting = <String>[];
  var refused = 0;
  for (final (outbox, noun) in [
    (ref.read(customerOutboxProvider), 'new customer'),
    (ref.read(invoiceOutboxProvider), 'invoice'),
    (ref.read(receiptOutboxProvider), 'collection'),
    (ref.read(returnOutboxProvider), 'return'),
    (ref.read(customerLocationOutboxProvider), 'customer location'),
  ]) {
    final entries = await outbox.unconfirmed();
    final pending = entries.where((e) => e.status == OutboxStatus.pending).length;
    refused += entries.length - pending;
    if (pending > 0) waiting.add('$pending $noun${pending == 1 ? '' : 's'}');
  }
  final unreceived = waiting.isNotEmpty || refused > 0;
  if (!unreceived && !always) return true;
  if (!context.mounted) return false;

  final message = [
    if (waiting.isNotEmpty)
      'Not sent yet: ${waiting.join(', ')}. They stay on this phone and are sent only when you sign in here again. '
          'To send them now, stay signed in and connect to the internet.',
    if (refused > 0)
      'Refused by the server: $refused. The office does not have ${refused == 1 ? 'it' : 'them'}.',
    ?note,
  ].join('\n\n');

  final ok = await showDialog<bool>(
    context: context,
    builder: (c) => AlertDialog(
      title: const Text('Sign out?'),
      content: message.isEmpty ? null : Text(message),
      actions: [
        TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Cancel')),
        FilledButton(onPressed: () => Navigator.pop(c, true), child: Text(unreceived ? 'Sign out anyway' : 'Sign out')),
      ],
    ),
  );
  return ok == true;
}
