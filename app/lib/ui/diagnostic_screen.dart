import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../l10n/strings.dart';
import '../services/diagnostic_log.dart';

class DiagnosticScreen extends StatelessWidget {
  const DiagnosticScreen({super.key, required this.version});
  final String version;

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    final log = DiagnosticLog.instance;
    return Scaffold(
      appBar: AppBar(title: Text(s.diagnostics), actions: [
        IconButton(icon: const Icon(Icons.copy), tooltip: s.copyReport, onPressed: () async {
          await Clipboard.setData(ClipboardData(text: log.report(version)));
          if (context.mounted) {
            ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(s.reportCopied)));
          }
        }),
      ]),
      body: ListenableBuilder(listenable: log, builder: (context, _) =>
        SingleChildScrollView(padding: const EdgeInsets.all(16),
          child: SelectableText(log.report(version), textDirection: TextDirection.ltr))),
    );
  }
}
