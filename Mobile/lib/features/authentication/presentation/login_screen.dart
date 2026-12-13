import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/config/app_config.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/brand.dart';
import '../../../core/widgets/state_views.dart';
import '../application/session_controller.dart';

class LoginScreen extends ConsumerStatefulWidget {
  const LoginScreen({super.key});

  @override
  ConsumerState<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends ConsumerState<LoginScreen> with SingleTickerProviderStateMixin {
  final _form = GlobalKey<FormState>();
  final _login = TextEditingController();
  final _password = TextEditingController();
  final _passwordFocus = FocusNode();
  bool _obscure = true;
  bool _busy = false;
  String? _error;

  late final AnimationController _intro = AnimationController(vsync: this, duration: const Duration(milliseconds: 700))..forward();
  late final _heroIn = CurvedAnimation(parent: _intro, curve: const Interval(0, 0.7, curve: Curves.easeOutCubic));
  late final _panelIn = CurvedAnimation(parent: _intro, curve: const Interval(0.15, 1, curve: Curves.easeOutCubic));

  @override
  void dispose() {
    _intro.dispose();
    _login.dispose();
    _password.dispose();
    _passwordFocus.dispose();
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

  String get _greeting {
    final h = DateTime.now().hour;
    if (h < 12) return 'Good morning';
    if (h < 17) return 'Good afternoon';
    return 'Good evening';
  }

  @override
  Widget build(BuildContext context) {
    final session = ref.watch(sessionProvider);
    final keyboardOpen = MediaQuery.viewInsetsOf(context).bottom > 0;

    final notices = <Widget>[
      if (!AppConfig.isConfigured)
        const Notice(
          tone: NoticeTone.danger,
          title: 'Server not configured',
          message: 'This build has no API_BASE_URL. Rebuild with --dart-define=API_BASE_URL=...',
        ),
      if (session.expiredNotice && _error == null)
        const Notice(tone: NoticeTone.info, message: 'Your session ended. Please sign in again.'),
      if (session.deviceError != null && _error == null && session.status == SessionStatus.unauthenticated)
        Notice(tone: NoticeTone.warning, message: session.deviceError!),
      if (_error != null) Notice(tone: NoticeTone.danger, message: _error!),
    ];

    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light.copyWith(statusBarColor: Colors.transparent),
      child: Scaffold(
        backgroundColor: AppColors.navy,
        body: BrandBackdrop(
          child: LayoutBuilder(
            builder: (context, box) => SingleChildScrollView(
              child: ConstrainedBox(
                constraints: BoxConstraints(minHeight: box.maxHeight),
                child: IntrinsicHeight(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                    // Hero
                    SafeArea(
                      bottom: false,
                      child: FadeTransition(
                        opacity: _heroIn,
                        child: SlideTransition(
                          position: Tween(begin: const Offset(0, -0.08), end: Offset.zero).animate(_heroIn),
                          child: AnimatedPadding(
                            duration: const Duration(milliseconds: 220),
                            curve: Curves.easeOut,
                            padding: EdgeInsets.fromLTRB(28, keyboardOpen ? 20 : 44, 28, keyboardOpen ? 24 : 40),
                            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                              Row(children: [
                                const BrandMark(size: 52),
                                const SizedBox(width: 14),
                                Expanded(
                                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                                    const Text('Wellawaya ERP',
                                        style: TextStyle(color: Colors.white, fontSize: 19, fontWeight: FontWeight.w700, letterSpacing: -0.2)),
                                    const SizedBox(height: 2),
                                    Text('SALES REPRESENTATIVE',
                                        style: TextStyle(
                                            color: Colors.white.withValues(alpha: 0.55),
                                            fontSize: 11,
                                            fontWeight: FontWeight.w600,
                                            letterSpacing: 1.8)),
                                  ]),
                                ),
                              ]),
                              if (!keyboardOpen) ...[
                                const SizedBox(height: 40),
                                Text('$_greeting,',
                                    style: TextStyle(color: Colors.white.withValues(alpha: 0.7), fontSize: 17, fontWeight: FontWeight.w500)),
                                const SizedBox(height: 4),
                                const Text('Welcome back',
                                    style: TextStyle(color: Colors.white, fontSize: 32, fontWeight: FontWeight.w800, letterSpacing: -0.8, height: 1.1)),
                                const SizedBox(height: 10),
                                Text('Sign in to manage your route, customers and invoices.',
                                    style: TextStyle(color: Colors.white.withValues(alpha: 0.62), fontSize: 14.5, height: 1.4)),
                              ],
                            ]),
                          ),
                        ),
                      ),
                    ),

                    // Form panel
                    Expanded(
                      child: SlideTransition(
                        position: Tween(begin: const Offset(0, 0.12), end: Offset.zero).animate(_panelIn),
                        child: FadeTransition(
                          opacity: _panelIn,
                          child: Container(
                            decoration: const BoxDecoration(
                              color: AppColors.surface,
                              borderRadius: BorderRadius.vertical(top: Radius.circular(30)),
                              boxShadow: [BoxShadow(color: Color(0x40000000), blurRadius: 30, offset: Offset(0, -6))],
                            ),
                            child: SafeArea(
                              top: false,
                              child: Center(
                                child: ConstrainedBox(
                                  constraints: const BoxConstraints(maxWidth: 440),
                                  child: Padding(
                                    padding: const EdgeInsets.fromLTRB(24, 14, 24, 20),
                                    child: Form(
                                      key: _form,
                                      child: AutofillGroup(
                                        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                                          Center(
                                            child: Container(
                                              width: 40,
                                              height: 4,
                                              decoration:
                                                  BoxDecoration(color: AppColors.border, borderRadius: BorderRadius.circular(4)),
                                            ),
                                          ),
                                          const SizedBox(height: 22),
                                          Text('Sign in', style: Theme.of(context).textTheme.headlineSmall),
                                          const SizedBox(height: 4),
                                          const Text('Use your ERP username or email.', style: TextStyle(color: AppColors.fgMuted)),
                                          const SizedBox(height: 20),
                                          for (final n in notices) ...[n, const SizedBox(height: 14)],
                                          const _FieldLabel('Username or email'),
                                          TextFormField(
                                            key: const Key('login-field'),
                                            controller: _login,
                                            autofillHints: const [AutofillHints.username],
                                            keyboardType: TextInputType.emailAddress,
                                            autocorrect: false,
                                            textInputAction: TextInputAction.next,
                                            onFieldSubmitted: (_) => _passwordFocus.requestFocus(),
                                            decoration: _input(hint: 'username or name@company.com', icon: Icons.person_outline_rounded),
                                            validator: (v) => (v == null || v.trim().isEmpty) ? 'Enter your username or email' : null,
                                          ),
                                          const SizedBox(height: 16),
                                          const _FieldLabel('Password'),
                                          TextFormField(
                                            key: const Key('password-field'),
                                            controller: _password,
                                            focusNode: _passwordFocus,
                                            obscureText: _obscure,
                                            autofillHints: const [AutofillHints.password],
                                            textInputAction: TextInputAction.done,
                                            onFieldSubmitted: (_) => _submit(),
                                            decoration: _input(
                                              hint: 'Enter your password',
                                              icon: Icons.lock_outline_rounded,
                                              suffix: IconButton(
                                                tooltip: _obscure ? 'Show password' : 'Hide password',
                                                icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined,
                                                    color: AppColors.fgSubtle),
                                                onPressed: () => setState(() => _obscure = !_obscure),
                                              ),
                                            ),
                                            validator: (v) => (v == null || v.isEmpty) ? 'Enter your password' : null,
                                          ),
                                          const SizedBox(height: 26),
                                          _SignInButton(
                                            busy: _busy,
                                            onPressed: _busy || !AppConfig.isConfigured ? null : _submit,
                                          ),
                                          const SizedBox(height: 18),
                                          const Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                                            Icon(Icons.verified_user_outlined, size: 15, color: AppColors.success),
                                            SizedBox(width: 6),
                                            Flexible(child: Text('New devices are approved by your administrator',
                                                style: TextStyle(color: AppColors.fgSubtle, fontSize: 12.5))),
                                          ]),
                                          const Spacer(),
                                          const SizedBox(height: 24),
                                          const Text('CodePlay Studios · Prototype build',
                                              textAlign: TextAlign.center, style: TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
                                        ]),
                                      ),
                                    ),
                                  ),
                                ),
                              ),
                            ),
                          ),
                        ),
                      ),
                    ),
                  ]),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  InputDecoration _input({required String hint, required IconData icon, Widget? suffix}) => InputDecoration(
        hintText: hint,
        hintStyle: const TextStyle(color: AppColors.fgSubtle),
        prefixIcon: Icon(icon, color: AppColors.fgSubtle),
        suffixIcon: suffix,
        fillColor: AppColors.surface2,
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 17),
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: BorderSide.none),
        enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: Colors.transparent)),
        focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: AppColors.accent, width: 1.6)),
        errorBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: AppColors.danger)),
        focusedErrorBorder:
            OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: AppColors.danger, width: 1.6)),
      );
}

class _FieldLabel extends StatelessWidget {
  const _FieldLabel(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(left: 2, bottom: 8),
        child: Text(text, style: const TextStyle(fontSize: 13.5, fontWeight: FontWeight.w600, color: AppColors.fg)),
      );
}

/// Gradient primary button with a loading state.
class _SignInButton extends StatelessWidget {
  const _SignInButton({required this.busy, required this.onPressed});

  final bool busy;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    final enabled = onPressed != null;
    return AnimatedOpacity(
      duration: const Duration(milliseconds: 200),
      opacity: enabled || busy ? 1 : 0.5,
      child: DecoratedBox(
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(14),
          gradient: const LinearGradient(colors: [Color(0xFF3D6CF0), AppColors.accent, AppColors.accentHover]),
          boxShadow: enabled
              ? [BoxShadow(color: AppColors.accent.withValues(alpha: 0.35), blurRadius: 18, offset: const Offset(0, 8))]
              : null,
        ),
        child: FilledButton(
          key: const Key('login-button'),
          onPressed: onPressed,
          style: FilledButton.styleFrom(
            backgroundColor: Colors.transparent,
            disabledBackgroundColor: Colors.transparent,
            disabledForegroundColor: Colors.white,
            shadowColor: Colors.transparent,
            minimumSize: const Size.fromHeight(56),
            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
          ),
          child: AnimatedSwitcher(
            duration: const Duration(milliseconds: 200),
            child: busy
                ? const SizedBox(
                    key: ValueKey('busy'),
                    width: 22,
                    height: 22,
                    child: CircularProgressIndicator(strokeWidth: 2.4, color: Colors.white),
                  )
                : const Row(key: ValueKey('idle'), mainAxisSize: MainAxisSize.min, children: [
                    Text('Sign in'),
                    SizedBox(width: 8),
                    Icon(Icons.arrow_forward_rounded, size: 20),
                  ]),
          ),
        ),
      ),
    );
  }
}
