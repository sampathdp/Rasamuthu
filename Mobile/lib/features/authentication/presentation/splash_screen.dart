import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/widgets/brand.dart';

/// Becomes true once the splash intro has played, so a fast session restore
/// does not cut the animation short. The router waits for it.
final splashCompleteProvider = StateProvider<bool>((ref) => false);

class SplashScreen extends ConsumerStatefulWidget {
  const SplashScreen({super.key});

  static const duration = Duration(milliseconds: 1800);

  @override
  ConsumerState<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends ConsumerState<SplashScreen> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: SplashScreen.duration);

  late final _logoScale = CurvedAnimation(parent: _c, curve: const Interval(0, 0.45, curve: Curves.easeOutBack));
  late final _logoFade = CurvedAnimation(parent: _c, curve: const Interval(0, 0.3, curve: Curves.easeOut));
  late final _text = CurvedAnimation(parent: _c, curve: const Interval(0.25, 0.65, curve: Curves.easeOutCubic));
  late final _footer = CurvedAnimation(parent: _c, curve: const Interval(0.5, 0.9, curve: Curves.easeOut));

  @override
  void initState() {
    super.initState();
    _c.forward().whenCompleteOrCancel(() {
      if (mounted) ref.read(splashCompleteProvider.notifier).state = true;
    });
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AnnotatedRegion<SystemUiOverlayStyle>(
        value: SystemUiOverlayStyle.light.copyWith(statusBarColor: Colors.transparent),
        child: Scaffold(
          body: BrandBackdrop(
            child: SafeArea(
              child: Column(children: [
                const Spacer(flex: 5),
                FadeTransition(
                  opacity: _logoFade,
                  child: ScaleTransition(scale: Tween(begin: 0.6, end: 1.0).animate(_logoScale), child: const BrandMark(size: 92)),
                ),
                const SizedBox(height: 28),
                FadeTransition(
                  opacity: _text,
                  child: SlideTransition(
                    position: Tween(begin: const Offset(0, 0.4), end: Offset.zero).animate(_text),
                    child: const Column(children: [
                      Text('Rasamuthu ERP',
                          style: TextStyle(color: Colors.white, fontSize: 30, fontWeight: FontWeight.w800, letterSpacing: -0.6)),
                      SizedBox(height: 6),
                      Text('SALES REPRESENTATIVE',
                          style: TextStyle(color: Color(0xFF8FA2D6), fontSize: 12.5, fontWeight: FontWeight.w600, letterSpacing: 3)),
                    ]),
                  ),
                ),
                const Spacer(flex: 4),
                FadeTransition(
                  opacity: _footer,
                  child: Column(children: [
                    SizedBox(
                      width: 120,
                      child: ClipRRect(
                        borderRadius: BorderRadius.circular(4),
                        child: LinearProgressIndicator(
                          minHeight: 3,
                          backgroundColor: Colors.white.withValues(alpha: 0.08),
                          valueColor: const AlwaysStoppedAnimation(Color(0xFF6E93FF)),
                        ),
                      ),
                    ),
                    const SizedBox(height: 18),
                    const Text('CodePlay Studios', style: TextStyle(color: Color(0xFF6B7591), fontSize: 12, letterSpacing: 0.4)),
                  ]),
                ),
                const SizedBox(height: 28),
              ]),
            ),
          ),
        ),
      );
}
