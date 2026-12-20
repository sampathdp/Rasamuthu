import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/state_views.dart';
import '../application/session_controller.dart';
import 'sign_out.dart';

/// Shown after sign-in while the password is still the one an administrator set (new account
/// or reset). The server refuses every other call until the representative chooses their own.
class ChangePasswordScreen extends ConsumerStatefulWidget {
  const ChangePasswordScreen({super.key});

  @override
  ConsumerState<ChangePasswordScreen> createState() => _ChangePasswordScreenState();
}

class _ChangePasswordScreenState extends ConsumerState<ChangePasswordScreen> {
  final _form = GlobalKey<FormState>();
  final _current = TextEditingController();
  final _password = TextEditingController();
  final _confirm = TextEditingController();
  bool _obscure = true;
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _current.dispose();
    _password.dispose();
    _confirm.dispose();
    super.dispose();
  }

  /// Mirrors the server policy: at least 10 characters with upper and lower case letters and a number.
  static String? _policy(String? v) {
    if (v == null || v.isEmpty) return 'Enter a new password';
    if (v.length < 10) return 'Use at least 10 characters';
    if (!RegExp('[a-z]').hasMatch(v) || !RegExp('[A-Z]').hasMatch(v)) return 'Use upper and lower case letters';
    if (!RegExp(r'\d').hasMatch(v)) return 'Include at least one number';
    return null;
  }

  Future<void> _submit() async {
    if (_busy || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(sessionProvider.notifier).changePassword(currentPassword: _current.text, newPassword: _password.text);
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _error = e.code == 'VALIDATION_FAILED' && e.validationMessages.isNotEmpty ? e.validationMessages.join('\n') : e.userMessage);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(sessionProvider).user;
    final toggle = IconButton(
      tooltip: _obscure ? 'Show passwords' : 'Hide passwords',
      icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined),
      onPressed: () => setState(() => _obscure = !_obscure),
    );

    return Scaffold(
      body: SafeArea(
        child: Form(
          key: _form,
          child: ListView(padding: const EdgeInsets.all(24), children: [
            const SizedBox(height: 24),
            Center(
              child: Container(
                padding: const EdgeInsets.all(22),
                decoration: const BoxDecoration(color: AppColors.accentSoft, shape: BoxShape.circle),
                child: const Icon(Icons.key_rounded, size: 44, color: AppColors.accent),
              ),
            ),
            const SizedBox(height: 18),
            Text('Choose your password', textAlign: TextAlign.center, style: Theme.of(context).textTheme.headlineSmall),
            const SizedBox(height: 14),
            Notice(
              tone: NoticeTone.info,
              message: 'Hi ${user?.name ?? ''}. Your password was set by an administrator. '
                  'Choose your own password before you continue. Only you will know it.',
            ),
            if (_error != null) ...[const SizedBox(height: 14), Notice(tone: NoticeTone.danger, message: _error!)],
            const SizedBox(height: 20),
            TextFormField(
              key: const Key('current-password-field'),
              controller: _current,
              obscureText: _obscure,
              autofillHints: const [AutofillHints.password],
              textInputAction: TextInputAction.next,
              decoration: InputDecoration(labelText: 'Password from your administrator', suffixIcon: toggle),
              validator: (v) => (v == null || v.isEmpty) ? 'Enter the password you signed in with' : null,
            ),
            const SizedBox(height: 16),
            TextFormField(
              key: const Key('new-password-field'),
              controller: _password,
              obscureText: _obscure,
              autofillHints: const [AutofillHints.newPassword],
              textInputAction: TextInputAction.next,
              decoration: const InputDecoration(
                labelText: 'New password',
                helperText: 'At least 10 characters with upper and lower case letters and a number.',
                helperMaxLines: 2,
              ),
              validator: (v) {
                final problem = _policy(v);
                if (problem != null) return problem;
                return v == _current.text ? 'Choose a password different from the current one' : null;
              },
            ),
            const SizedBox(height: 16),
            TextFormField(
              key: const Key('confirm-password-field'),
              controller: _confirm,
              obscureText: _obscure,
              autofillHints: const [AutofillHints.newPassword],
              textInputAction: TextInputAction.done,
              onFieldSubmitted: (_) => _submit(),
              decoration: const InputDecoration(labelText: 'Confirm new password'),
              validator: (v) => v != _password.text ? 'The passwords do not match' : null,
            ),
            const SizedBox(height: 24),
            FilledButton.icon(
              key: const Key('change-password-button'),
              onPressed: _busy ? null : _submit,
              icon: _busy
                  ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : const Icon(Icons.check_rounded),
              label: const Text('Save password and continue'),
            ),
            const SizedBox(height: 16),
            TextButton(onPressed: () async {
              if (await confirmSignOut(context, ref, always: false)) await ref.read(sessionProvider.notifier).logout();
            }, child: const Text('Sign out')),
          ]),
        ),
      ),
    );
  }
}
