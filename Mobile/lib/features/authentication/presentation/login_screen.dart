import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/config/app_config.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/state_views.dart';
import '../application/session_controller.dart';

class LoginScreen extends ConsumerStatefulWidget {
  const LoginScreen({super.key});

  @override
  ConsumerState<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends ConsumerState<LoginScreen> {
  final _form = GlobalKey<FormState>();
  final _login = TextEditingController();
  final _password = TextEditingController();
  bool _obscure = true;
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _login.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_busy || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(sessionProvider.notifier).login(_login.text, _password.text);
    } on ApiException catch (e) {
      setState(() => _error = e.code == 'VALIDATION_FAILED' && e.validationMessages.isNotEmpty ? e.validationMessages.join('\n') : e.userMessage);
    } catch (e) {
      setState(() => _error = 'Sign-in failed: $e');
    } finally {
      _password.clear();
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = ref.watch(sessionProvider);
    return Scaffold(
      backgroundColor: AppColors.navy,
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                const SizedBox(height: 12),
                Row(children: [
                  Container(
                    width: 48,
                    height: 48,
                    decoration: BoxDecoration(color: AppColors.accent, borderRadius: BorderRadius.circular(14)),
                    child: const Icon(Icons.local_shipping_outlined, color: Colors.white),
                  ),
                  const SizedBox(width: 12),
                  const Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text('Wellawaya ERP', style: TextStyle(color: Colors.white, fontSize: 22, fontWeight: FontWeight.w700)),
                    Text('Sales representative', style: TextStyle(color: Color(0xFFAEB7CC))),
                  ]),
                ]),
                const SizedBox(height: 32),
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(20),
                    child: Form(
                      key: _form,
                      child: AutofillGroup(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                          Text('Sign in', style: Theme.of(context).textTheme.titleLarge),
                          const SizedBox(height: 4),
                          const Text('Use your ERP username or email.', style: TextStyle(color: AppColors.fgMuted)),
                          const SizedBox(height: 18),
                          if (!AppConfig.isConfigured) ...[
                            const Notice(
                              tone: NoticeTone.danger,
                              title: 'Server not configured',
                              message: 'This build has no API_BASE_URL. Rebuild with --dart-define=API_BASE_URL=...',
                            ),
                            const SizedBox(height: 14),
                          ],
                          if (session.expiredNotice && _error == null) ...[
                            const Notice(tone: NoticeTone.info, message: 'Your session ended. Please sign in again.'),
                            const SizedBox(height: 14),
                          ],
                          if (session.deviceError != null && _error == null && session.status == SessionStatus.unauthenticated) ...[
                            Notice(tone: NoticeTone.warning, message: session.deviceError!),
                            const SizedBox(height: 14),
                          ],
                          if (_error != null) ...[
                            Notice(tone: NoticeTone.danger, message: _error!),
                            const SizedBox(height: 14),
                          ],
                          TextFormField(
                            key: const Key('login-field'),
                            controller: _login,
                            autofillHints: const [AutofillHints.username],
                            textInputAction: TextInputAction.next,
                            decoration: const InputDecoration(labelText: 'Username or email', prefixIcon: Icon(Icons.person_outline_rounded)),
                            validator: (v) => (v == null || v.trim().isEmpty) ? 'Enter your username or email' : null,
                          ),
                          const SizedBox(height: 12),
                          TextFormField(
                            key: const Key('password-field'),
                            controller: _password,
                            obscureText: _obscure,
                            autofillHints: const [AutofillHints.password],
                            textInputAction: TextInputAction.done,
                            onFieldSubmitted: (_) => _submit(),
                            decoration: InputDecoration(
                              labelText: 'Password',
                              prefixIcon: const Icon(Icons.lock_outline_rounded),
                              suffixIcon: IconButton(
                                tooltip: _obscure ? 'Show password' : 'Hide password',
                                icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined),
                                onPressed: () => setState(() => _obscure = !_obscure),
                              ),
                            ),
                            validator: (v) => (v == null || v.isEmpty) ? 'Enter your password' : null,
                          ),
                          const SizedBox(height: 20),
                          FilledButton(
                            key: const Key('login-button'),
                            onPressed: _busy || !AppConfig.isConfigured ? null : _submit,
                            child: _busy
                                ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.4, color: Colors.white))
                                : const Text('Sign in'),
                          ),
                        ]),
                      ),
                    ),
                  ),
                ),
                const SizedBox(height: 16),
                const Text('CodePlay Studios · Prototype build',
                    textAlign: TextAlign.center, style: TextStyle(color: Color(0xFF7D879E), fontSize: 12)),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}
