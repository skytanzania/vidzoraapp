import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../app_state.dart';
import '../config.dart';
import '../l10n.dart';
import '../theme.dart';
import '../widgets/common.dart';

class SplashScreen extends StatelessWidget {
  const SplashScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Container(
        decoration: const BoxDecoration(
          gradient: RadialGradient(colors: [Color(0xFF2E1065), VZ.bg], radius: 1.1, center: Alignment(0, -0.3)),
        ),
        child: Center(
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            const Logo(size: 54),
            const SizedBox(height: 14),
            Text('AI STUDIO', style: TextStyle(letterSpacing: 8, color: VZ.mute.withValues(alpha: 0.9), fontWeight: FontWeight.w700)),
            const SizedBox(height: 40),
            const SizedBox(width: 26, height: 26, child: CircularProgressIndicator(strokeWidth: 2.5)),
          ]),
        ),
      ),
    );
  }
}

class ConfigErrorScreen extends StatelessWidget {
  const ConfigErrorScreen({super.key, required this.message});
  final String message;

  String _text(BuildContext context) {
    if (message == 'network') return tr(context, 'networkError');
    if (message.startsWith('server:')) {
      final parts = message.split(':');
      final status = parts.length > 1 ? parts[1] : '';
      return '${tr(context, 'error')} (HTTP $status)';
    }
    return message;
  }

  @override
  Widget build(BuildContext context) {
    final st = context.read<AppState>();
    return Scaffold(
      body: Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            const Icon(Icons.wifi_off_rounded, size: 56, color: VZ.mute),
            const SizedBox(height: 16),
            Text(_text(context), textAlign: TextAlign.center, style: const TextStyle(fontSize: 16)),
            const SizedBox(height: 10),
            Text(AppConfig.apiBase, textAlign: TextAlign.center, style: const TextStyle(fontSize: 12, color: VZ.mute)),
            const SizedBox(height: 24),
            SizedBox(width: 200, child: GradientButton(label: tr(context, 'retry'), onPressed: st.retry)),
          ]),
        ),
      ),
    );
  }
}

class LanguageScreen extends StatefulWidget {
  const LanguageScreen({super.key, this.firstRun = false});
  final bool firstRun;

  @override
  State<LanguageScreen> createState() => _LanguageScreenState();
}

class _LanguageScreenState extends State<LanguageScreen> {
  late String _selected;

  @override
  void initState() {
    super.initState();
    _selected = context.read<AppState>().locale.languageCode;
  }

  @override
  Widget build(BuildContext context) {
    final st = context.read<AppState>();
    return Scaffold(
      appBar: widget.firstRun ? null : AppBar(title: Text(tr(context, 'language'))),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 20),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (widget.firstRun) ...[
              const SizedBox(height: 30),
              const Center(child: Logo(size: 44)),
              const SizedBox(height: 24),
              Text(tr(context, 'chooseLanguage'), textAlign: TextAlign.center, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
              const SizedBox(height: 18),
            ],
            Expanded(
              child: GridView.count(
                crossAxisCount: 2,
                childAspectRatio: 2.6,
                mainAxisSpacing: 10,
                crossAxisSpacing: 10,
                padding: const EdgeInsets.only(top: 8, bottom: 16),
                children: supportedLanguages.entries.map((e) {
                  final on = e.key == _selected;
                  return InkWell(
                    borderRadius: BorderRadius.circular(16),
                    onTap: () {
                      setState(() => _selected = e.key);
                      if (!widget.firstRun) {
                        st.setLanguage(e.key);
                        Navigator.pop(context);
                      }
                    },
                    child: AnimatedContainer(
                      duration: const Duration(milliseconds: 180),
                      alignment: Alignment.center,
                      decoration: BoxDecoration(
                        color: on ? VZ.violet.withValues(alpha: 0.25) : VZ.surface,
                        borderRadius: BorderRadius.circular(16),
                        border: Border.all(color: on ? VZ.violet : VZ.line, width: on ? 1.8 : 1),
                      ),
                      child: Text(e.value, style: TextStyle(fontWeight: on ? FontWeight.w800 : FontWeight.w600, fontSize: 15)),
                    ),
                  );
                }).toList(),
              ),
            ),
            if (widget.firstRun)
              Padding(
                padding: const EdgeInsets.only(bottom: 20),
                child: GradientButton(label: tr(context, 'continueBtn'), onPressed: () => st.setLanguage(_selected)),
              ),
          ]),
        ),
      ),
    );
  }
}

class AuthScreen extends StatefulWidget {
  const AuthScreen({super.key});

  @override
  State<AuthScreen> createState() => _AuthScreenState();
}

class _AuthScreenState extends State<AuthScreen> {
  bool _register = true;
  bool _busy = false;
  bool _hide = true;
  final _name = TextEditingController();
  final _email = TextEditingController();
  final _pass = TextEditingController();

  @override
  void dispose() {
    _name.dispose();
    _email.dispose();
    _pass.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    final st = context.read<AppState>();
    FocusScope.of(context).unfocus();
    setState(() => _busy = true);
    try {
      if (_register) {
        await st.register(_name.text.trim(), _email.text.trim(), _pass.text);
      } else {
        await st.login(_email.text.trim(), _pass.text);
      }
    } catch (e) {
      if (mounted) toast(errorText(context, e));
    }
    if (mounted) setState(() => _busy = false);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Container(
        decoration: const BoxDecoration(
          gradient: RadialGradient(colors: [Color(0xFF241046), VZ.bg], radius: 1.2, center: Alignment(0.8, -1)),
        ),
        child: SafeArea(
          child: ListView(padding: const EdgeInsets.fromLTRB(22, 30, 22, 30), children: [
            Row(children: [
              const Logo(size: 34),
              const Spacer(),
              IconButton(
                icon: const Icon(Icons.translate_rounded),
                onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const LanguageScreen())),
              ),
            ]),
            const SizedBox(height: 36),
            Text(tr(context, 'welcomeTitle'), style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w900, height: 1.1)),
            const SizedBox(height: 8),
            Text(tr(context, 'welcomeSub'), style: const TextStyle(color: VZ.mute, fontSize: 16)),
            const SizedBox(height: 28),
            Container(
              padding: const EdgeInsets.all(4),
              decoration: BoxDecoration(color: VZ.surface, borderRadius: BorderRadius.circular(14), border: Border.all(color: VZ.line)),
              child: Row(children: [
                _tabBtn(tr(context, 'register'), _register, () => setState(() => _register = true)),
                _tabBtn(tr(context, 'login'), !_register, () => setState(() => _register = false)),
              ]),
            ),
            const SizedBox(height: 20),
            if (_register) ...[
              TextField(controller: _name, textCapitalization: TextCapitalization.words, decoration: InputDecoration(hintText: tr(context, 'name'), prefixIcon: const Icon(Icons.person_outline_rounded))),
              const SizedBox(height: 12),
            ],
            TextField(
              controller: _email,
              keyboardType: TextInputType.emailAddress,
              autofillHints: const [AutofillHints.email],
              decoration: InputDecoration(hintText: tr(context, 'email'), prefixIcon: const Icon(Icons.alternate_email_rounded)),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _pass,
              obscureText: _hide,
              onSubmitted: (_) => _submit(),
              decoration: InputDecoration(
                hintText: tr(context, 'password'),
                prefixIcon: const Icon(Icons.lock_outline_rounded),
                suffixIcon: IconButton(icon: Icon(_hide ? Icons.visibility_rounded : Icons.visibility_off_rounded), onPressed: () => setState(() => _hide = !_hide)),
              ),
            ),
            if (!_register)
              Align(
                alignment: AlignmentDirectional.centerEnd,
                child: TextButton(
                  onPressed: () => showModalBottomSheet(context: context, isScrollControlled: true, builder: (_) => ForgotSheet(initialEmail: _email.text.trim())),
                  child: Text(tr(context, 'forgotPassword')),
                ),
              ),
            const SizedBox(height: 20),
            GradientButton(label: tr(context, _register ? 'register' : 'login'), loading: _busy, onPressed: _submit),
            const SizedBox(height: 22),
            Text(tr(context, 'contentRules'), textAlign: TextAlign.center, style: const TextStyle(color: VZ.mute, fontSize: 12)),
          ]),
        ),
      ),
    );
  }

  Widget _tabBtn(String label, bool on, VoidCallback onTap) => Expanded(
        child: InkWell(
          borderRadius: BorderRadius.circular(11),
          onTap: onTap,
          child: AnimatedContainer(
            duration: const Duration(milliseconds: 180),
            height: 44,
            alignment: Alignment.center,
            decoration: BoxDecoration(gradient: on ? VZ.gradient : null, borderRadius: BorderRadius.circular(11)),
            child: Text(label, style: TextStyle(fontWeight: FontWeight.w800, color: on ? Colors.white : VZ.mute)),
          ),
        ),
      );
}

class ForgotSheet extends StatefulWidget {
  const ForgotSheet({super.key, required this.initialEmail});
  final String initialEmail;

  @override
  State<ForgotSheet> createState() => _ForgotSheetState();
}

class _ForgotSheetState extends State<ForgotSheet> {
  late final _email = TextEditingController(text: widget.initialEmail);
  final _code = TextEditingController();
  final _pass = TextEditingController();
  bool _sent = false;
  bool _busy = false;

  @override
  void dispose() {
    _email.dispose();
    _code.dispose();
    _pass.dispose();
    super.dispose();
  }

  Future<void> _go() async {
    final st = context.read<AppState>();
    setState(() => _busy = true);
    try {
      if (!_sent) {
        await st.forgotPassword(_email.text.trim());
        if (!mounted) return;
        toast(tr(context, 'codeSent'));
        setState(() {
          _sent = true;
          _busy = false;
        });
        return;
      } else {
        await st.resetPassword(_email.text.trim(), _code.text.trim(), _pass.text);
        if (mounted) Navigator.pop(context);
      }
    } catch (e) {
      if (mounted) toast(errorText(context, e));
    }
    if (mounted) setState(() => _busy = false);
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.fromLTRB(22, 22, 22, MediaQuery.of(context).viewInsets.bottom + 24),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text(tr(context, 'resetPassword'), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
        const SizedBox(height: 16),
        TextField(controller: _email, enabled: !_sent, keyboardType: TextInputType.emailAddress, decoration: InputDecoration(hintText: tr(context, 'email'))),
        if (_sent) ...[
          const SizedBox(height: 12),
          TextField(controller: _code, keyboardType: TextInputType.number, maxLength: 6, decoration: InputDecoration(hintText: tr(context, 'resetCode'), counterText: '')),
          const SizedBox(height: 12),
          TextField(controller: _pass, obscureText: true, decoration: InputDecoration(hintText: tr(context, 'newPassword'))),
        ],
        const SizedBox(height: 18),
        GradientButton(label: tr(context, _sent ? 'resetPassword' : 'sendCode'), loading: _busy, onPressed: _go),
      ]),
    );
  }
}
