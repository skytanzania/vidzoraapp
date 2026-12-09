import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../app_state.dart';
import '../l10n.dart';
import '../theme.dart';

/// Global messenger so services can show snackbars from anywhere.
final GlobalKey<ScaffoldMessengerState> messengerKey = GlobalKey<ScaffoldMessengerState>();

void toast(String message) {
  messengerKey.currentState
    ?..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(message)));
}

/// Human message for any error (server messages are already user friendly).
String errorText(BuildContext context, Object e) {
  if (e is ApiException) {
    if (e.isNetwork) return tr(context, 'networkError');
    if (e.code == 'server_error') return tr(context, 'error');
    return e.message;
  }
  return tr(context, 'error');
}

class GradientButton extends StatelessWidget {
  const GradientButton({super.key, required this.label, this.onPressed, this.icon, this.loading = false, this.trailing});
  final String label;
  final VoidCallback? onPressed;
  final IconData? icon;
  final bool loading;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final enabled = onPressed != null && !loading;
    return Opacity(
      opacity: enabled ? 1 : 0.55,
      child: DecoratedBox(
        decoration: BoxDecoration(
          gradient: VZ.gradient,
          borderRadius: BorderRadius.circular(16),
          boxShadow: [BoxShadow(color: VZ.violet.withValues(alpha: 0.35), blurRadius: 20, offset: const Offset(0, 8))],
        ),
        child: Material(
          color: Colors.transparent,
          child: InkWell(
            borderRadius: BorderRadius.circular(16),
            onTap: enabled ? onPressed : null,
            child: SizedBox(
              height: 56,
              child: Center(
                child: loading
                    ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2.6, color: Colors.white))
                    : Row(mainAxisSize: MainAxisSize.min, children: [
                        if (icon != null) ...[Icon(icon, color: Colors.white), const SizedBox(width: 8)],
                        Flexible(child: Text(label, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white, fontSize: 16, fontWeight: FontWeight.w800))),
                        if (trailing != null) ...[const SizedBox(width: 10), trailing!],
                      ]),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class CreditChip extends StatelessWidget {
  const CreditChip({super.key});

  @override
  Widget build(BuildContext context) {
    final st = context.watch<AppState>();
    return InkWell(
      borderRadius: BorderRadius.circular(30),
      onTap: () => st.tab.value = 2,
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
        decoration: BoxDecoration(color: VZ.surface, borderRadius: BorderRadius.circular(30), border: Border.all(color: VZ.line)),
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          const Icon(Icons.bolt_rounded, color: VZ.gold, size: 18),
          const SizedBox(width: 4),
          Text('${st.credits}', style: const TextStyle(fontWeight: FontWeight.w800)),
          if (st.user?.isPro == true) ...[
            const SizedBox(width: 6),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 1),
              decoration: BoxDecoration(gradient: VZ.gradient, borderRadius: BorderRadius.circular(6)),
              child: const Text('PRO', style: TextStyle(fontSize: 10, fontWeight: FontWeight.w900, color: Colors.white)),
            ),
          ],
        ]),
      ),
    );
  }
}

class Logo extends StatelessWidget {
  const Logo({super.key, this.size = 36});
  final double size;

  @override
  Widget build(BuildContext context) {
    return Row(mainAxisSize: MainAxisSize.min, children: [
      Container(
        width: size,
        height: size,
        decoration: BoxDecoration(gradient: VZ.gradient, borderRadius: BorderRadius.circular(size * 0.3)),
        child: Icon(Icons.play_arrow_rounded, color: Colors.white, size: size * 0.75),
      ),
      SizedBox(width: size * 0.3),
      ShaderMask(
        shaderCallback: (r) => VZ.gradient.createShader(r),
        child: Text('VIDZORA', style: TextStyle(fontSize: size * 0.62, fontWeight: FontWeight.w900, letterSpacing: 1.2, color: Colors.white)),
      ),
    ]);
  }
}

class SectionTitle extends StatelessWidget {
  const SectionTitle(this.text, {super.key, this.trailing});
  final String text;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 18, bottom: 10),
        child: Row(children: [
          Expanded(child: Text(text, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: VZ.text))),
          if (trailing != null) trailing!,
        ]),
      );
}

class StatusBadge extends StatelessWidget {
  const StatusBadge(this.status, {super.key});
  final String status;

  @override
  Widget build(BuildContext context) {
    final (color, icon) = switch (status) {
      'completed' => (VZ.ok, Icons.check_circle_rounded),
      'failed' => (VZ.bad, Icons.error_rounded),
      'processing' => (VZ.cyan, Icons.auto_awesome_rounded),
      _ => (VZ.gold, Icons.hourglass_top_rounded),
    };
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
      decoration: BoxDecoration(color: Colors.black.withValues(alpha: 0.6), borderRadius: BorderRadius.circular(20)),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        Icon(icon, size: 13, color: color),
        const SizedBox(width: 4),
        Text(tr(context, status), style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: color)),
      ]),
    );
  }
}
