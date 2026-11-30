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
  String _tunnel = '';

  @override
  void initState() {
    super.initState();
    _readTunnel();
  }

  Future<void> _readTunnel() async {
    try {
      final lines = await const MethodChannel('freevpn/tunnel_diagnostics').invokeMethod<String>('read');
      if (mounted) setState(() => _tunnel = lines ?? '');
    } on PlatformException {
      // The Flutter log remains available.
    } on MissingPluginException {
      // Only Android has the native tunnel service.
    }
  }

  String _report(DiagnosticLog log) => [
    log.report(widget.version), ..._tunnel.split('\n').where((line) => DiagnosticLog.isRecent(line, DateTime.now())),
  ].join('\n');

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    final log = DiagnosticLog.instance;
    return Scaffold(
      appBar: AppBar(title: Text(s.diagnostics), actions: [
        IconButton(icon: const Icon(Icons.copy), tooltip: s.copyReport, onPressed: () async {
          await _readTunnel();
          if (!mounted) return;
          await Clipboard.setData(ClipboardData(text: _report(log)));
          if (context.mounted) {
            ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(s.reportCopied)));
          }
        }),
      ]),
      body: ListenableBuilder(listenable: log, builder: (context, _) =>
        SingleChildScrollView(padding: const EdgeInsets.all(16),
          child: SelectableText(_report(log), textDirection: TextDirection.ltr))),
    );
  }
}
