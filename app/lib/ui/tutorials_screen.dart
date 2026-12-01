import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../l10n/strings.dart';

class TutorialsScreen extends StatefulWidget {
  const TutorialsScreen({super.key, required this.dio});
  final Dio dio;

  @override
  State<TutorialsScreen> createState() => _TutorialsScreenState();
}

class _TutorialsScreenState extends State<TutorialsScreen> {
  static const player = MethodChannel('freevpn/tutorials');
  final titles = <int, String>{};
  int page = 0;
  int requestedPage = 1;
  bool more = true;
  bool loading = false;
  bool failed = false;
  int? opening;

  @override
  void initState() {
    super.initState();
    load(1);
  }

  Future<void> load(int next) async {
    if (loading) return;
    requestedPage = next;
    setState(() {
      loading = true;
      failed = false;
    });
    try {
      final result = await widget.dio.get<Map<String, dynamic>>(
          '/api/v1/tutorials',
          queryParameters: {'page': next});
      final body = result.data!;
      final batch = {
        for (final row in body['data'] as List)
          row['id'] as int: row['title'] as String
      };
      final last = body['last_page'] as int;
      if (!mounted) return;
      if (next == 1) titles.clear();
      titles.addAll(batch);
      page = next;
      more = next < last;
    } catch (_) {
      if (mounted) failed = true;
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  Future<void> play(int id) async {
    if (opening != null) return;
    setState(() => opening = id);
    try {
      final result =
          await widget.dio.get<Map<String, dynamic>>('/api/v1/tutorials/$id');
      final detail = result.data!['data'] as Map;
      final url = Uri.parse(detail['video_url'] as String);
      if (!url.isScheme('https') ||
          url.host.isEmpty ||
          url.userInfo.isNotEmpty) {
        throw const FormatException('Invalid video URL');
      }
      if (!mounted || ModalRoute.isCurrentOf(context) != true) return;
      final t = S.of(context);
      await player.invokeMethod<void>('play', {
        'title': detail['title'] as String,
        'url': url.toString(),
        'error': t.tutorialPlayError,
        'retry': t.retry,
      });
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text(S.of(context).tutorialPlayError)));
      }
    } finally {
      if (mounted) setState(() => opening = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = S.of(context);
    final rows = titles.entries.toList();
    return Scaffold(
      appBar: AppBar(title: Text(t.tutorials)),
      body: SafeArea(
          child: RefreshIndicator(
        onRefresh: () => load(1),
        child: ListView.builder(
          physics: const AlwaysScrollableScrollPhysics(),
          itemCount: rows.length + 1,
          itemBuilder: (context, index) {
            if (index < rows.length) {
              final row = rows[index];
              return ListTile(
                leading: const Icon(Icons.play_circle_outline_rounded),
                title: Text(row.value),
                enabled: opening == null,
                trailing: opening == row.key
                    ? const SizedBox.square(
                        dimension: 20,
                        child: CircularProgressIndicator(strokeWidth: 2))
                    : null,
                onTap: () => play(row.key),
              );
            }
            if (loading) {
              return const Center(
                  child: Padding(
                      padding: EdgeInsets.all(24),
                      child: CircularProgressIndicator()));
            }
            if (failed) {
              return Column(children: [
                Text(t.tutorialListError),
                TextButton(
                    onPressed: () => load(requestedPage), child: Text(t.retry)),
              ]);
            }
            if (rows.isEmpty) {
              return Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(t.noTutorials, textAlign: TextAlign.center));
            }
            return more
                ? Center(
                    child: TextButton(
                        onPressed: () => load(page + 1),
                        child: Text(t.moreTutorials)))
                : const SizedBox.shrink();
          },
        ),
      )),
    );
  }
}
