import 'package:flutter/material.dart';

import '../errors/api_exception.dart';
import '../theme/app_theme.dart';

class LoadingView extends StatelessWidget {
  const LoadingView({super.key, this.label});

  final String? label;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            const SizedBox(width: 28, height: 28, child: CircularProgressIndicator(strokeWidth: 2.6)),
            if (label != null) ...[
              const SizedBox(height: 14),
              Text(label!, style: const TextStyle(color: AppColors.fgMuted)),
            ],
          ]),
        ),
      );
}

/// Full error state with retry. Shows the backend message and request id when present.
class ErrorView extends StatelessWidget {
  const ErrorView({super.key, required this.error, this.onRetry, this.compact = false});

  final Object error;
  final VoidCallback? onRetry;
  final bool compact;

  @override
  Widget build(BuildContext context) {
    final api = error is ApiException ? error as ApiException : null;
    final title = switch (api?.kind) {
      ApiFailureKind.network => 'No connection',
      ApiFailureKind.forbidden => 'Not permitted',
      ApiFailureKind.notFound => 'Not found',
      ApiFailureKind.server => 'Server problem',
      _ => 'Something went wrong',
    };
    final icon = switch (api?.kind) {
      ApiFailureKind.network => Icons.wifi_off_rounded,
      ApiFailureKind.forbidden => Icons.lock_outline_rounded,
      ApiFailureKind.notFound => Icons.search_off_rounded,
      _ => Icons.error_outline_rounded,
    };
    final message = api?.userMessage ?? error.toString();
    return Center(
      child: Padding(
        padding: EdgeInsets.all(compact ? 16 : 32),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Icon(icon, size: compact ? 32 : 44, color: AppColors.fgSubtle),
          const SizedBox(height: 12),
          Text(title, style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 6),
          Text(message, textAlign: TextAlign.center, style: const TextStyle(color: AppColors.fgMuted)),
          if (api?.requestId != null) ...[
            const SizedBox(height: 6),
            Text('Ref ${api!.requestId}', style: const TextStyle(color: AppColors.fgSubtle, fontSize: 11)),
          ],
          if (onRetry != null) ...[
            const SizedBox(height: 16),
            OutlinedButton.icon(onPressed: onRetry, icon: const Icon(Icons.refresh_rounded), label: const Text('Try again')),
          ],
        ]),
      ),
    );
  }
}

class EmptyView extends StatelessWidget {
  const EmptyView({super.key, required this.title, this.message, this.icon = Icons.inbox_outlined, this.action});

  final String title;
  final String? message;
  final IconData icon;
  final Widget? action;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Container(
              padding: const EdgeInsets.all(16),
              decoration: const BoxDecoration(color: AppColors.surface3, shape: BoxShape.circle),
              child: Icon(icon, size: 30, color: AppColors.fgMuted),
            ),
            const SizedBox(height: 14),
            Text(title, style: Theme.of(context).textTheme.titleMedium, textAlign: TextAlign.center),
            if (message != null) ...[
              const SizedBox(height: 6),
              Text(message!, textAlign: TextAlign.center, style: const TextStyle(color: AppColors.fgMuted)),
            ],
            if (action != null) ...[const SizedBox(height: 16), action!],
          ]),
        ),
      );
}

enum NoticeTone { info, success, warning, danger }

/// Inline banner for warnings, unavailable features and confirmations.
class Notice extends StatelessWidget {
  const Notice({super.key, required this.message, this.title, this.tone = NoticeTone.info, this.action});

  final String? title;
  final String message;
  final NoticeTone tone;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final (bg, fg, icon) = switch (tone) {
      NoticeTone.info => (AppColors.infoSoft, AppColors.info, Icons.info_outline_rounded),
      NoticeTone.success => (AppColors.successSoft, AppColors.success, Icons.check_circle_outline_rounded),
      NoticeTone.warning => (AppColors.warningSoft, AppColors.warning, Icons.warning_amber_rounded),
      NoticeTone.danger => (AppColors.dangerSoft, AppColors.danger, Icons.error_outline_rounded),
    };
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(12)),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Icon(icon, color: fg, size: 20),
        const SizedBox(width: 10),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            if (title != null)
              Padding(
                padding: const EdgeInsets.only(bottom: 2),
                child: Text(title!, style: TextStyle(color: fg, fontWeight: FontWeight.w700)),
              ),
            Text(message, style: const TextStyle(color: AppColors.fg, height: 1.35)),
            if (action != null) Padding(padding: const EdgeInsets.only(top: 8), child: action!),
          ]),
        ),
      ]),
    );
  }
}
