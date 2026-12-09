import 'dart:async';
import 'dart:io';
import 'dart:ui' show FontFeature;

import 'package:cross_file/cross_file.dart';
import 'package:flutter/material.dart';
import 'package:gal/gal.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:provider/provider.dart';
import 'package:share_plus/share_plus.dart';
import 'package:video_player/video_player.dart';

import '../api.dart';
import '../app_state.dart';
import '../l10n.dart';
import '../models.dart';
import '../theme.dart';
import '../widgets/common.dart';

class VideoScreen extends StatefulWidget {
  const VideoScreen({super.key, required this.job});
  final Job job;

  @override
  State<VideoScreen> createState() => _VideoScreenState();
}

class _VideoScreenState extends State<VideoScreen> with SingleTickerProviderStateMixin {
  late Job _job = widget.job;
  VideoPlayerController? _ctrl;
  Timer? _poll;
  bool _saving = false;
  bool _sharing = false;
  late final AnimationController _pulse = AnimationController(vsync: this, duration: const Duration(seconds: 2))..repeat(reverse: true);
  final DateTime _openedAt = DateTime.now();

  @override
  void initState() {
    super.initState();
    if (_job.isPending) _schedulePoll();
    if (_job.isDone) _initPlayer();
  }

  @override
  void dispose() {
    _poll?.cancel();
    _ctrl?.dispose();
    _pulse.dispose();
    super.dispose();
  }

  void _schedulePoll() {
    _poll?.cancel();
    _poll = Timer(const Duration(seconds: 5), _refresh);
  }

  Future<void> _refresh() async {
    final st = context.read<AppState>();
    try {
      final j = await Api.instance.post('job', {'id': _job.id});
      final job = Job.fromJson(j['job'] as Map<String, dynamic>);
      st.setCredits((j['credits'] as num).toInt());
      if (!mounted) return;
      setState(() => _job = job);
      if (job.isDone) {
        st.libraryVersion.value++;
        _initPlayer();
        return;
      }
      if (job.isFailed) {
        st.libraryVersion.value++;
        return;
      }
    } catch (_) {}
    if (mounted) _schedulePoll();
  }

  Future<void> _initPlayer() async {
    if (_job.videoUrl.isEmpty) return;
    final c = VideoPlayerController.networkUrl(Uri.parse(_job.videoUrl));
    try {
      await c.initialize();
      await c.setLooping(true);
      await c.play();
      if (!mounted) {
        c.dispose();
        return;
      }
      setState(() => _ctrl = c);
    } catch (_) {
      c.dispose();
    }
  }

  /// Downloads the video once into the app's temp folder.
  Future<String> _localFile() async {
    final dir = await getTemporaryDirectory();
    final f = File('${dir.path}/VIDZORA_${_job.id}.mp4');
    if (await f.exists() && await f.length() > 1000) return f.path;
    final client = http.Client();
    try {
      final res = await client.send(http.Request('GET', Uri.parse(_job.videoUrl)));
      if (res.statusCode != 200) throw ApiException('download', code: 'network');
      final sink = f.openWrite();
      await res.stream.pipe(sink);
    } finally {
      client.close();
    }
    return f.path;
  }

  Future<void> _save() async {
    setState(() => _saving = true);
    try {
      if (!await Gal.hasAccess()) await Gal.requestAccess();
      await Gal.putVideo(await _localFile());
      if (mounted) toast(tr(context, 'savedToGallery'));
    } catch (e) {
      if (mounted) toast(errorText(context, e));
    }
    if (mounted) setState(() => _saving = false);
  }

  Future<void> _share() async {
    setState(() => _sharing = true);
    try {
      final path = await _localFile();
      await SharePlus.instance.share(ShareParams(files: [XFile(path, mimeType: 'video/mp4')], text: 'Made with VIDZORA AI STUDIO 🎬'));
    } catch (e) {
      if (mounted) toast(errorText(context, e));
    }
    if (mounted) setState(() => _sharing = false);
  }

  void _reuse() {
    final st = context.read<AppState>();
    st.reusePrompt.value = _job.prompt;
    st.tab.value = 0;
    Navigator.pop(context);
  }

  Future<void> _delete() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr(ctx, 'deleteConfirm')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr(ctx, 'cancel'))),
          FilledButton(style: FilledButton.styleFrom(backgroundColor: VZ.bad), onPressed: () => Navigator.pop(ctx, true), child: Text(tr(ctx, 'delete'))),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    try {
      await Api.instance.post('delete_job', {'id': _job.id});
      if (!mounted) return;
      context.read<AppState>().libraryVersion.value++;
      Navigator.pop(context);
    } catch (e) {
      if (mounted) toast(errorText(context, e));
    }
  }

  Future<void> _report() async {
    final reason = await showModalBottomSheet<String>(
      context: context,
      builder: (ctx) => SafeArea(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Padding(padding: const EdgeInsets.all(18), child: Text(tr(ctx, 'reportTitle'), style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800))),
          for (final r in ['reasonSexual', 'reasonViolent', 'reasonHate', 'reasonOther'])
            ListTile(leading: const Icon(Icons.flag_outlined), title: Text(tr(ctx, r)), onTap: () => Navigator.pop(ctx, r)),
          const SizedBox(height: 8),
        ]),
      ),
    );
    if (reason == null) return;
    try {
      await Api.instance.post('report', {'id': _job.id, 'reason': reason});
      if (mounted) toast(tr(context, 'reportSent'));
    } catch (e) {
      if (mounted) toast(errorText(context, e));
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(tr(context, _job.status), style: const TextStyle(fontWeight: FontWeight.w800)),
        actions: [
          if (_job.isDone) IconButton(tooltip: tr(context, 'report'), icon: const Icon(Icons.flag_outlined), onPressed: _report),
          if (!_job.isPending) IconButton(tooltip: tr(context, 'delete'), icon: const Icon(Icons.delete_outline_rounded), onPressed: _delete),
        ],
      ),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 6, 16, 30), children: [
        _media(),
        const SizedBox(height: 16),
        if (_job.isDone)
          Row(children: [
            Expanded(child: _action(Icons.download_rounded, tr(context, 'download'), _saving, _save)),
            const SizedBox(width: 10),
            Expanded(child: _action(Icons.share_rounded, tr(context, 'share'), _sharing, _share)),
          ]),
        if (_job.isFailed)
          Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(color: VZ.bad.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(14), border: Border.all(color: VZ.bad.withValues(alpha: 0.4))),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_job.error.isEmpty ? tr(context, 'error') : _job.error),
              if (_job.refunded) ...[
                const SizedBox(height: 6),
                Row(children: [
                  const Icon(Icons.replay_rounded, size: 16, color: VZ.ok),
                  const SizedBox(width: 6),
                  Text('${tr(context, 'refunded')} (+${_job.cost})', style: const TextStyle(color: VZ.ok, fontWeight: FontWeight.w700)),
                ]),
              ],
            ]),
          ),
        const SizedBox(height: 18),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              SelectableText(_job.prompt, style: const TextStyle(fontSize: 15, height: 1.4)),
              const SizedBox(height: 12),
              Wrap(spacing: 8, runSpacing: 8, children: [
                _pill(Icons.movie_filter_rounded, _job.model),
                _pill(Icons.timer_outlined, '${_job.duration}s'),
                if (_job.aspect.isNotEmpty) _pill(Icons.aspect_ratio_rounded, _job.aspect),
                _pill(Icons.bolt_rounded, '${_job.cost}'),
              ]),
              const SizedBox(height: 10),
              Align(
                alignment: AlignmentDirectional.centerStart,
                child: TextButton.icon(onPressed: _reuse, icon: const Icon(Icons.replay_rounded), label: Text(tr(context, 'reusePrompt'))),
              ),
            ]),
          ),
        ),
      ]),
    );
  }

  Widget _media() {
    final ratio = _ctrl?.value.aspectRatio ?? (_job.aspect.isEmpty ? 1.0 : _job.aspectValue);
    final c = _ctrl;
    if (_job.isDone && c != null && c.value.isInitialized) {
      return ClipRRect(
        borderRadius: BorderRadius.circular(18),
        child: ConstrainedBox(
          constraints: BoxConstraints(maxHeight: MediaQuery.of(context).size.height * 0.62),
          child: AspectRatio(
            aspectRatio: ratio,
            child: Stack(fit: StackFit.expand, children: [
              GestureDetector(
                onTap: () {
                  c.value.isPlaying ? c.pause() : c.play();
                  setState(() {});
                },
                child: VideoPlayer(c),
              ),
              if (!c.value.isPlaying) const IgnorePointer(child: Center(child: Icon(Icons.play_circle_fill_rounded, size: 64, color: Colors.white70))),
              Positioned(
                top: 10,
                left: 10,
                child: Container(
                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                  decoration: BoxDecoration(color: Colors.black54, borderRadius: BorderRadius.circular(8)),
                  child: Text(tr(context, 'aiLabel'), style: const TextStyle(fontSize: 11, fontWeight: FontWeight.w700)),
                ),
              ),
              Positioned(left: 0, right: 0, bottom: 0, child: VideoProgressIndicator(c, allowScrubbing: true, colors: const VideoProgressColors(playedColor: VZ.cyan))),
            ]),
          ),
        ),
      );
    }
    final boxRatio = ratio < 0.75 ? 0.75 : ratio;
    return AspectRatio(
      aspectRatio: boxRatio,
      child: AnimatedBuilder(
        animation: _pulse,
        builder: (context, _) => Container(
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(18),
            gradient: LinearGradient(
              colors: [Color.lerp(const Color(0xFF2E1065), const Color(0xFF0E3A47), _pulse.value)!, VZ.surface],
              begin: Alignment.topLeft,
              end: Alignment.bottomRight,
            ),
            image: _job.imageUrl.isNotEmpty
                ? DecorationImage(image: NetworkImage(_job.imageUrl), fit: BoxFit.cover, opacity: _job.isPending ? 0.35 : 0.6)
                : null,
          ),
          child: Center(
            child: Padding(
              padding: const EdgeInsets.all(22),
              child: _job.isPending
                  ? Column(mainAxisSize: MainAxisSize.min, children: [
                      const SizedBox(width: 46, height: 46, child: CircularProgressIndicator(strokeWidth: 3.5, color: VZ.cyan)),
                      const SizedBox(height: 18),
                      Text(tr(context, 'generatingTitle'), textAlign: TextAlign.center, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                      const SizedBox(height: 8),
                      Text(tr(context, 'generatingSub'), textAlign: TextAlign.center, style: const TextStyle(color: VZ.mute)),
                      const SizedBox(height: 12),
                      StreamBuilder<int>(
                        stream: Stream.periodic(const Duration(seconds: 1), (i) => i),
                        builder: (context, _) {
                          final s = DateTime.now().difference(_openedAt).inSeconds;
                          return Text('${s ~/ 60}:${(s % 60).toString().padLeft(2, '0')}', style: const TextStyle(fontFeatures: [FontFeature.tabularFigures()], color: VZ.cyan));
                        },
                      ),
                    ])
                  : _job.isDone
                      ? const CircularProgressIndicator()
                      : const Icon(Icons.error_outline_rounded, size: 56, color: VZ.bad),
            ),
          ),
        ),
      ),
    );
  }

  Widget _action(IconData icon, String label, bool busy, VoidCallback onTap) => OutlinedButton.icon(
        style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(50), side: const BorderSide(color: VZ.line), shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14))),
        onPressed: busy ? null : onTap,
        icon: busy ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)) : Icon(icon),
        label: Text(label, style: const TextStyle(fontWeight: FontWeight.w700)),
      );

  Widget _pill(IconData icon, String text) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
        decoration: BoxDecoration(color: VZ.surface2, borderRadius: BorderRadius.circular(20)),
        child: Row(mainAxisSize: MainAxisSize.min, children: [Icon(icon, size: 14, color: VZ.mute), const SizedBox(width: 5), Text(text, style: const TextStyle(fontSize: 12))]),
      );
}
