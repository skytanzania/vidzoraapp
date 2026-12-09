import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../app_state.dart';
import '../l10n.dart';
import '../models.dart';
import '../theme.dart';
import '../widgets/common.dart';
import 'video.dart';

class LibraryScreen extends StatefulWidget {
  const LibraryScreen({super.key});

  @override
  State<LibraryScreen> createState() => _LibraryScreenState();
}

class _LibraryScreenState extends State<LibraryScreen> {
  final List<Job> _jobs = [];
  int _next = 0;
  bool _loading = true;
  bool _loadingMore = false;
  Object? _error;
  Timer? _poll;
  late final AppState _st;
  final _scroll = ScrollController();

  @override
  void initState() {
    super.initState();
    _st = context.read<AppState>();
    _st.libraryVersion.addListener(_load);
    _scroll.addListener(() {
      if (_scroll.position.pixels > _scroll.position.maxScrollExtent - 400) _loadMore();
    });
    _load();
  }

  @override
  void dispose() {
    _st.libraryVersion.removeListener(_load);
    _poll?.cancel();
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final j = await Api.instance.post('jobs');
      final list = (j['jobs'] as List).map((e) => Job.fromJson(e as Map<String, dynamic>)).toList();
      _st.setCredits((j['credits'] as num).toInt());
      if (!mounted) return;
      setState(() {
        _jobs
          ..clear()
          ..addAll(list);
        _next = (j['next'] as num?)?.toInt() ?? 0;
        _error = null;
        _loading = false;
      });
    } catch (e) {
      if (mounted) setState(() {
        _error = e;
        _loading = false;
      });
    }
    _schedulePoll();
  }

  Future<void> _loadMore() async {
    if (_next == 0 || _loadingMore) return;
    setState(() => _loadingMore = true);
    try {
      final j = await Api.instance.post('jobs', {'before': _next});
      final list = (j['jobs'] as List).map((e) => Job.fromJson(e as Map<String, dynamic>)).toList();
      if (mounted) {
        setState(() {
          _jobs.addAll(list);
          _next = (j['next'] as num?)?.toInt() ?? 0;
        });
      }
    } catch (_) {}
    if (mounted) setState(() => _loadingMore = false);
  }

  void _schedulePoll() {
    _poll?.cancel();
    if (_jobs.any((j) => j.isPending)) _poll = Timer(const Duration(seconds: 7), _load);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'library'), style: const TextStyle(fontWeight: FontWeight.w800)), actions: const [CreditChip(), SizedBox(width: 12)]),
      body: RefreshIndicator(onRefresh: _load, child: _body()),
    );
  }

  Widget _body() {
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_error != null && _jobs.isEmpty) {
      return ListView(children: [
        const SizedBox(height: 120),
        const Icon(Icons.cloud_off_rounded, size: 50, color: VZ.mute),
        const SizedBox(height: 12),
        Text(errorText(context, _error!), textAlign: TextAlign.center),
        const SizedBox(height: 12),
        Center(child: TextButton(onPressed: _load, child: Text(tr(context, 'retry')))),
      ]);
    }
    if (_jobs.isEmpty) {
      return ListView(padding: const EdgeInsets.all(30), children: [
        const SizedBox(height: 80),
        Container(
          width: 90,
          height: 90,
          alignment: Alignment.center,
          decoration: const BoxDecoration(gradient: VZ.softGradient, shape: BoxShape.circle),
          child: const Icon(Icons.movie_filter_rounded, size: 44, color: VZ.cyan),
        ),
        const SizedBox(height: 18),
        Text(tr(context, 'noVideos'), textAlign: TextAlign.center, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
        const SizedBox(height: 22),
        GradientButton(label: tr(context, 'startCreating'), icon: Icons.auto_awesome, onPressed: () => _st.tab.value = 0),
      ]);
    }
    return GridView.builder(
      controller: _scroll,
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(14, 6, 14, 24),
      gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(crossAxisCount: 2, mainAxisSpacing: 12, crossAxisSpacing: 12, childAspectRatio: 0.72),
      itemCount: _jobs.length + (_loadingMore ? 1 : 0),
      itemBuilder: (context, i) {
        if (i >= _jobs.length) return const Center(child: CircularProgressIndicator());
        final job = _jobs[i];
        return JobCard(
          job: job,
          onTap: () async {
            await Navigator.push(context, MaterialPageRoute(builder: (_) => VideoScreen(job: job)));
            _load();
          },
        );
      },
    );
  }
}

class JobCard extends StatelessWidget {
  const JobCard({super.key, required this.job, required this.onTap});
  final Job job;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      borderRadius: BorderRadius.circular(18),
      onTap: onTap,
      child: ClipRRect(
        borderRadius: BorderRadius.circular(18),
        child: Stack(fit: StackFit.expand, children: [
          if (job.imageUrl.isNotEmpty)
            Image.network(job.imageUrl, fit: BoxFit.cover, errorBuilder: (_, __, ___) => const DecoratedBox(decoration: BoxDecoration(gradient: VZ.softGradient)))
          else
            const DecoratedBox(decoration: BoxDecoration(gradient: VZ.softGradient)),
          const DecoratedBox(
            decoration: BoxDecoration(
              gradient: LinearGradient(begin: Alignment.topCenter, end: Alignment.bottomCenter, colors: [Colors.transparent, Color(0xDD000000)], stops: [0.45, 1]),
            ),
          ),
          Center(
            child: job.isPending
                ? const SizedBox(width: 34, height: 34, child: CircularProgressIndicator(strokeWidth: 3, color: VZ.cyan))
                : Icon(job.isDone ? Icons.play_circle_fill_rounded : Icons.error_outline_rounded, size: 48, color: job.isDone ? Colors.white : VZ.bad),
          ),
          Positioned(top: 8, left: 8, child: StatusBadge(job.status)),
          Positioned(
            left: 10,
            right: 10,
            bottom: 10,
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(job.prompt, maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13, height: 1.25)),
              const SizedBox(height: 4),
              Text('${job.duration}s · ${job.aspect.isEmpty ? 'auto' : job.aspect}', style: const TextStyle(color: VZ.mute, fontSize: 11)),
            ]),
          ),
        ]),
      ),
    );
  }
}
