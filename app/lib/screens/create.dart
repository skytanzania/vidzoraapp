import 'dart:io';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../app_state.dart';
import '../l10n.dart';
import '../models.dart';
import '../theme.dart';
import '../widgets/common.dart';
import 'video.dart';

const _textIdeas = [
  'A majestic lion walking across the Serengeti at golden hour, slow cinematic tracking shot',
  'Futuristic Dar es Salaam skyline at night, flying cars and neon lights reflecting on the ocean',
  'A cute robot baking bread in a cozy kitchen, warm morning light, steam rising',
  'Turquoise waves on a Zanzibar beach, drone shot rising over palm trees at sunrise',
  'An astronaut riding a horse on Mars, epic wide shot, red dust swirling',
  'A paper boat sailing down a rainy city street, macro shot, reflections everywhere',
];

const _photoIdeas = [
  'Gentle smile, hair moving in the wind, camera slowly zooms in',
  'The scene comes alive: clouds drift, water ripples, birds fly past',
  'Slow cinematic orbit around the subject, soft dramatic lighting',
  'The person turns to the camera and waves happily',
];

String styleLabel(BuildContext context, String key) =>
    key.isEmpty ? '' : tr(context, 'style${key[0].toUpperCase()}${key.substring(1)}');

class CreateScreen extends StatefulWidget {
  const CreateScreen({super.key});

  @override
  State<CreateScreen> createState() => _CreateScreenState();
}

class _CreateScreenState extends State<CreateScreen> {
  final _prompt = TextEditingController();
  final _negative = TextEditingController();
  String _mode = 't2v';
  final Map<String, String> _modelByMode = {};
  String _style = 'none';
  String _aspect = '';
  String _duration = '';
  File? _image;
  String? _uploaded;
  bool _uploading = false;
  bool _enhancing = false;
  bool _generating = false;

  late final AppState _st;

  @override
  void initState() {
    super.initState();
    _st = context.read<AppState>();
    _st.reusePrompt.addListener(_onReuse);
    _prompt.addListener(() => setState(() {}));
  }

  @override
  void dispose() {
    _st.reusePrompt.removeListener(_onReuse);
    _prompt.dispose();
    _negative.dispose();
    super.dispose();
  }

  void _onReuse() {
    final p = _st.reusePrompt.value;
    if (p == null) return;
    _prompt.text = p;
    _st.reusePrompt.value = null;
  }

  AiModel? _model(AppState st) {
    final list = st.modelsFor(_mode);
    if (list.isEmpty) return null;
    final code = _modelByMode[_mode];
    return list.firstWhere((m) => m.code == code, orElse: () => list.first);
  }

  void _syncOptions(AiModel m) {
    if (!m.durations.contains(_duration)) _duration = m.durations.first;
    if (m.aspects.isEmpty) {
      _aspect = '';
    } else if (!m.aspects.contains(_aspect)) {
      _aspect = m.aspects.contains('9:16') ? '9:16' : m.aspects.first;
    }
  }

  Future<void> _pickImage() async {
    final x = await ImagePicker().pickImage(source: ImageSource.gallery, maxWidth: 2048, maxHeight: 2048, imageQuality: 92);
    if (x == null) return;
    final f = File(x.path);
    setState(() {
      _image = f;
      _uploaded = null;
      _uploading = true;
    });
    try {
      final j = await Api.instance.upload('upload_image', 'image', f);
      if (mounted) setState(() => _uploaded = '${j['file']}');
    } catch (e) {
      if (mounted) {
        toast(errorText(context, e));
        setState(() => _image = null);
      }
    }
    if (mounted) setState(() => _uploading = false);
  }

  Future<void> _enhance() async {
    if (_prompt.text.trim().isEmpty) return;
    setState(() => _enhancing = true);
    try {
      final j = await Api.instance.post('enhance_prompt', {'prompt': _prompt.text.trim()});
      _prompt.text = '${j['prompt']}';
    } catch (e) {
      if (mounted) toast(errorText(context, e));
    }
    if (mounted) setState(() => _enhancing = false);
  }

  void _needCredits(int cost) {
    showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr(ctx, 'notEnoughCredits')),
        content: Text(tr(ctx, 'notEnoughCreditsDesc', {'n': cost})),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text(tr(ctx, 'cancel'))),
          FilledButton(
            onPressed: () {
              Navigator.pop(ctx);
              _st.tab.value = 2;
            },
            child: Text(tr(ctx, 'getCredits')),
          ),
        ],
      ),
    );
  }

  Future<void> _generate(AiModel m) async {
    final cost = m.costFor(_duration);
    if (m.proOnly && _st.user?.isPro != true) {
      toast('${m.name}: ${tr(context, 'proPlan')}');
      _st.tab.value = 2;
      return;
    }
    if (_st.credits < cost) {
      _needCredits(cost);
      return;
    }
    FocusScope.of(context).unfocus();
    setState(() => _generating = true);
    try {
      final j = await Api.instance.post('generate', {
        'model': m.code,
        'prompt': _prompt.text.trim(),
        'negative': _negative.text.trim(),
        'style': _style,
        'aspect': _aspect,
        'duration': _duration,
        if (_mode == 'i2v') 'image': _uploaded,
      });
      _st.setCredits((j['credits'] as num).toInt());
      _st.libraryVersion.value++;
      final job = Job.fromJson(j['job'] as Map<String, dynamic>);
      if (mounted) {
        await Navigator.push(context, MaterialPageRoute(builder: (_) => VideoScreen(job: job)));
      }
    } on ApiException catch (e) {
      if (!mounted) return;
      if (e.code == 'no_credits') {
        _needCredits(cost);
      } else if (e.code == 'pro_required') {
        toast(e.message);
        _st.tab.value = 2;
      } else {
        toast(errorText(context, e));
      }
    } finally {
      if (mounted) setState(() => _generating = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final st = context.watch<AppState>();
    final model = _model(st);
    if (model != null) _syncOptions(model);
    final styles = (st.config['styles'] as List?)?.map((e) => '$e').toList() ?? const ['none'];
    final ideas = _mode == 't2v' ? _textIdeas : _photoIdeas;
    final cost = model?.costFor(_duration) ?? 0;
    final ready = model != null && _prompt.text.trim().length >= 3 && (_mode == 't2v' || (_uploaded != null && !_uploading));

    return Scaffold(
      appBar: AppBar(title: const Logo(size: 28), actions: const [CreditChip(), SizedBox(width: 12)]),
      body: Column(children: [
        Expanded(
          child: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 24), children: [
            _modeSwitch(),
            if (_mode == 'i2v') ...[const SizedBox(height: 16), _imageCard()],
            const SizedBox(height: 16),
            TextField(
              controller: _prompt,
              maxLines: 5,
              minLines: 3,
              maxLength: 1500,
              decoration: InputDecoration(
                hintText: tr(context, _mode == 't2v' ? 'promptHint' : 'photoPromptHint'),
                counterText: '',
              ),
            ),
            if (st.promptAssist)
              Align(
                alignment: AlignmentDirectional.centerEnd,
                child: TextButton.icon(
                  onPressed: _enhancing || _prompt.text.trim().isEmpty ? null : _enhance,
                  icon: _enhancing
                      ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
                      : const Icon(Icons.auto_fix_high_rounded, size: 18),
                  label: Text(tr(context, 'enhance')),
                ),
              ),
            SectionTitle(tr(context, 'inspiration')),
            SizedBox(
              height: 40,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                itemCount: ideas.length,
                separatorBuilder: (context, i) => const SizedBox(width: 8),
                itemBuilder: (_, i) => ActionChip(
                  avatar: const Icon(Icons.lightbulb_outline_rounded, size: 16, color: VZ.gold),
                  label: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 230), child: Text(ideas[i], overflow: TextOverflow.ellipsis)),
                  onPressed: () => _prompt.text = ideas[i],
                ),
              ),
            ),
            SectionTitle(tr(context, 'model')),
            ...st.modelsFor(_mode).map((m) => _modelTile(m, m.code == model?.code, st)),
            SectionTitle(tr(context, 'style')),
            Wrap(spacing: 8, runSpacing: 8, children: [
              for (final s in styles)
                ChoiceChip(label: Text(styleLabel(context, s)), selected: _style == s, onSelected: (_) => setState(() => _style = s)),
            ]),
            if (model != null && model.aspects.isNotEmpty) ...[
              SectionTitle(tr(context, 'aspectRatio')),
              Wrap(spacing: 8, children: [
                for (final a in model.aspects)
                  ChoiceChip(
                    avatar: _aspectIcon(a),
                    label: Text(a),
                    selected: _aspect == a,
                    onSelected: (_) => setState(() => _aspect = a),
                  ),
              ]),
            ],
            if (model != null) ...[
              SectionTitle(tr(context, 'duration')),
              Wrap(spacing: 8, children: [
                for (final d in model.durations)
                  ChoiceChip(label: Text(tr(context, 'seconds', {'n': d})), selected: _duration == d, onSelected: (_) => setState(() => _duration = d)),
              ]),
            ],
            const SizedBox(height: 10),
            Theme(
              data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
              child: ExpansionTile(
                tilePadding: EdgeInsets.zero,
                title: Text(tr(context, 'advanced'), style: const TextStyle(fontWeight: FontWeight.w700)),
                children: [
                  TextField(controller: _negative, maxLength: 400, decoration: InputDecoration(hintText: tr(context, 'negativeHint'), counterText: '')),
                ],
              ),
            ),
            Text(tr(context, 'contentRules'), style: const TextStyle(color: VZ.mute, fontSize: 12)),
          ]),
        ),
        Container(
          padding: const EdgeInsets.fromLTRB(16, 10, 16, 12),
          decoration: const BoxDecoration(color: VZ.bg, border: Border(top: BorderSide(color: VZ.line))),
          child: GradientButton(
            label: tr(context, 'generate'),
            icon: Icons.movie_creation_rounded,
            loading: _generating,
            onPressed: ready ? () => _generate(model!) : null,
            trailing: Container(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
              decoration: BoxDecoration(color: Colors.black.withValues(alpha: 0.25), borderRadius: BorderRadius.circular(10)),
              child: Row(mainAxisSize: MainAxisSize.min, children: [
                const Icon(Icons.bolt_rounded, size: 16, color: VZ.gold),
                Text('$cost', style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800)),
              ]),
            ),
          ),
        ),
      ]),
    );
  }

  Widget _modeSwitch() {
    Widget item(String mode, IconData icon, String label) {
      final on = _mode == mode;
      return Expanded(
        child: InkWell(
          borderRadius: BorderRadius.circular(14),
          onTap: () => setState(() => _mode = mode),
          child: AnimatedContainer(
            duration: const Duration(milliseconds: 200),
            height: 50,
            decoration: BoxDecoration(gradient: on ? VZ.gradient : null, borderRadius: BorderRadius.circular(14)),
            child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
              Icon(icon, size: 20, color: on ? Colors.white : VZ.mute),
              const SizedBox(width: 8),
              Flexible(child: Text(label, overflow: TextOverflow.ellipsis, style: TextStyle(fontWeight: FontWeight.w800, color: on ? Colors.white : VZ.mute))),
            ]),
          ),
        ),
      );
    }

    return Container(
      padding: const EdgeInsets.all(4),
      decoration: BoxDecoration(color: VZ.surface, borderRadius: BorderRadius.circular(18), border: Border.all(color: VZ.line)),
      child: Row(children: [
        item('t2v', Icons.text_fields_rounded, tr(context, 'textToVideo')),
        item('i2v', Icons.image_rounded, tr(context, 'imageToVideo')),
      ]),
    );
  }

  Widget _imageCard() {
    return InkWell(
      borderRadius: BorderRadius.circular(18),
      onTap: _uploading ? null : _pickImage,
      child: Container(
        height: 190,
        decoration: BoxDecoration(
          color: VZ.surface,
          borderRadius: BorderRadius.circular(18),
          border: Border.all(color: VZ.line),
          image: _image != null ? DecorationImage(image: FileImage(_image!), fit: BoxFit.cover) : null,
        ),
        child: _image == null
            ? Column(mainAxisAlignment: MainAxisAlignment.center, children: [
                Container(
                  padding: const EdgeInsets.all(14),
                  decoration: const BoxDecoration(gradient: VZ.gradient, shape: BoxShape.circle),
                  child: const Icon(Icons.add_photo_alternate_rounded, color: Colors.white, size: 30),
                ),
                const SizedBox(height: 10),
                Text(tr(context, 'pickImage'), style: const TextStyle(fontWeight: FontWeight.w700)),
              ])
            : Align(
                alignment: Alignment.bottomCenter,
                child: Container(
                  margin: const EdgeInsets.all(10),
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                  decoration: BoxDecoration(color: Colors.black.withValues(alpha: 0.65), borderRadius: BorderRadius.circular(20)),
                  child: Row(mainAxisSize: MainAxisSize.min, children: [
                    if (_uploading) const SizedBox(width: 14, height: 14, child: CircularProgressIndicator(strokeWidth: 2)),
                    if (!_uploading) const Icon(Icons.edit_rounded, size: 16),
                    const SizedBox(width: 6),
                    Text(tr(context, _uploading ? 'uploading' : 'changeImage'), style: const TextStyle(fontWeight: FontWeight.w700)),
                  ]),
                ),
              ),
      ),
    );
  }

  Widget _modelTile(AiModel m, bool selected, AppState st) {
    final locked = m.proOnly && st.user?.isPro != true;
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: InkWell(
        borderRadius: BorderRadius.circular(16),
        onTap: () => setState(() => _modelByMode[_mode] = m.code),
        child: AnimatedContainer(
          duration: const Duration(milliseconds: 180),
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: selected ? VZ.violet.withValues(alpha: 0.16) : VZ.surface,
            borderRadius: BorderRadius.circular(16),
            border: Border.all(color: selected ? VZ.violet : VZ.line, width: selected ? 1.6 : 1),
          ),
          child: Row(children: [
            Container(
              width: 42,
              height: 42,
              decoration: BoxDecoration(gradient: selected ? VZ.gradient : VZ.softGradient, borderRadius: BorderRadius.circular(12)),
              child: Icon(locked ? Icons.lock_rounded : Icons.movie_filter_rounded, color: Colors.white, size: 22),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  Flexible(child: Text(m.name, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w800))),
                  if (m.badge.isNotEmpty) ...[
                    const SizedBox(width: 6),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 1),
                      decoration: BoxDecoration(color: m.proOnly ? VZ.gold.withValues(alpha: 0.2) : VZ.cyan.withValues(alpha: 0.15), borderRadius: BorderRadius.circular(6)),
                      child: Text(m.badge, style: TextStyle(fontSize: 10, fontWeight: FontWeight.w900, color: m.proOnly ? VZ.gold : VZ.cyan)),
                    ),
                  ],
                ]),
                if (m.description.isNotEmpty) Text(m.description, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: VZ.mute, fontSize: 12.5)),
              ]),
            ),
            const SizedBox(width: 8),
            Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
              Row(mainAxisSize: MainAxisSize.min, children: [
                const Icon(Icons.bolt_rounded, size: 15, color: VZ.gold),
                Text('${m.costFor(m.durations.first)}', style: const TextStyle(fontWeight: FontWeight.w800)),
              ]),
              Text(tr(context, 'seconds', {'n': m.durations.first}), style: const TextStyle(color: VZ.mute, fontSize: 11)),
            ]),
          ]),
        ),
      ),
    );
  }

  Widget _aspectIcon(String a) {
    final p = a.split(':');
    final w = double.tryParse(p.first) ?? 1, h = double.tryParse(p.last) ?? 1;
    final scale = 14 / (w > h ? w : h);
    return Container(width: w * scale, height: h * scale, decoration: BoxDecoration(border: Border.all(color: VZ.text, width: 1.5), borderRadius: BorderRadius.circular(2)));
  }
}
