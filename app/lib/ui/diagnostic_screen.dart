import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../l10n/strings.dart';
import '../services/diagnostic_log.dart';

class DiagnosticScreen extends StatefulWidget {
  const DiagnosticScreen({super.key, required this.version});
  final String version;

  @override
  State<DiagnosticScreen> createState() => _DiagnosticScreenState();
}

class _DiagnosticScreenState extends State<DiagnosticScreen> {
  final _log = DiagnosticLog.instance;
  SupportLogLevel? _level;
  String _tunnel = '';
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _readTunnel();
    _timer = Timer.periodic(const Duration(seconds: 5), (_) {
      if (WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed) _readTunnel();
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  Future<void> _readTunnel() async {
    try {
      final lines = await const MethodChannel('freevpn/tunnel_diagnostics').invokeMethod<String>('read') ?? '';
      if (mounted && lines != _tunnel) setState(() => _tunnel = lines);
    } on PlatformException {
      // Flutter events remain available if the native service is unavailable.
    } on MissingPluginException {
      // Only Android has the native tunnel service.
    }
  }

  Future<void> _export({required bool share}) async {
    await _readTunnel();
    if (!mounted) return;
    final s = S.of(context);
    final messenger = ScaffoldMessenger.of(context);
    final text = _log.report(widget.version, tunnel: _tunnel, level: _level);
    try {
      if (share) {
        await const MethodChannel('freevpn/app_update').invokeMethod<void>('shareReport', {'text': text});
      } else {
        await Clipboard.setData(ClipboardData(text: text));
        messenger.showSnackBar(SnackBar(content: Text(s.reportCopied)));
      }
    } on PlatformException {
      messenger.showSnackBar(SnackBar(content: Text(s.shareFailed)));
    }
  }

  String _label(S s, SupportLogLevel? level) => switch (level) {
    SupportLogLevel.info => s.logInfo,
    SupportLogLevel.warning => s.logWarning,
    SupportLogLevel.error => s.logError,
    null => s.logAll,
  };

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(s.diagnostics), actions: [
        IconButton(icon: const Icon(Icons.copy), tooltip: s.copyReport, onPressed: () => _export(share: false)),
        IconButton(icon: const Icon(Icons.share_outlined), tooltip: s.shareReport, onPressed: () => _export(share: true)),
      ]),
      body: SafeArea(child: Column(children: [
        Padding(padding: const EdgeInsets.symmetric(horizontal: 12), child: Wrap(spacing: 6, children: [
          for (final level in <SupportLogLevel?>[null, ...SupportLogLevel.values])
            ChoiceChip(label: Text(_label(s, level)), selected: _level == level,
                onSelected: (_) => setState(() => _level = level)),
        ])),
        Expanded(child: ListenableBuilder(listenable: _log, builder: (context, _) {
          final events = _log.events(tunnel: _tunnel).reversed.where((e) => _level == null || e.level == _level).toList();
          if (events.isEmpty) return Center(child: Text(s.noLogEvents));
          return ListView.separated(
            padding: const EdgeInsets.all(12), itemCount: events.length,
            separatorBuilder: (context, index) => const Divider(),
            itemBuilder: (context, i) {
              final e = events[i];
              final color = switch (e.level) {
                SupportLogLevel.info => theme.colorScheme.primary,
                SupportLogLevel.warning => theme.brightness == Brightness.dark ? Colors.amber.shade300 : Colors.brown.shade700,
                SupportLogLevel.error => theme.colorScheme.error,
              };
              return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Wrap(alignment: WrapAlignment.spaceBetween, spacing: 8, children: [
                  Text(_label(s, e.level), style: theme.textTheme.labelMedium?.copyWith(color: color)),
                  Text(e.timestamp, textDirection: TextDirection.ltr, style: theme.textTheme.labelSmall),
                ]),
                SelectableText(e.message, textDirection: TextDirection.ltr),
              ]);
            },
          );
        })),
      ])),
    );
  }
}
