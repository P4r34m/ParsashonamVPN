import 'package:flutter/material.dart';

import '../../l10n/strings.dart';
import '../../services/diagnostic_log.dart';
import '../../services/support_chat.dart';

class SupportDiagnosticRequest extends StatefulWidget {
  const SupportDiagnosticRequest({
    super.key,
    required this.chat,
    required this.message,
  });

  final SupportChat chat;
  final ChatMessage message;

  @override
  State<SupportDiagnosticRequest> createState() =>
      _SupportDiagnosticRequestState();
}

class _SupportDiagnosticRequestState extends State<SupportDiagnosticRequest> {
  bool busy = false;

  String _purpose(S t) {
    final labels = widget.message.levels.map(
      (level) => switch (level) {
        SupportLogLevel.error => t.logError,
        SupportLogLevel.warning => t.logWarning,
        SupportLogLevel.info => t.logInfo,
      },
    );
    return t.diagnosticPurpose(labels.join(t == S.fa ? '، ' : ', '));
  }

  Future<void> _answer({required bool review}) async {
    if (busy) return;
    setState(() => busy = true);
    try {
      final t = S.of(context);
      String? report;
      if (review) {
        final tunnel = await DiagnosticLog.readTunnel();
        if (!mounted) return;
        final preview = DiagnosticLog.instance.requestedReport(
          widget.message.levels,
          t.noLogEvents,
          tunnel: tunnel,
        );
        final accepted = await showDialog<bool>(
          context: context,
          builder: (context) => AlertDialog(
            title: Text(t.diagnosticReview),
            scrollable: true,
            content: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(_purpose(t)),
                const SizedBox(height: 8),
                Text(t.diagnosticConsent),
                const Divider(),
                SelectableText(preview, textDirection: TextDirection.ltr),
              ],
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: Text(
                  MaterialLocalizations.of(context).cancelButtonLabel,
                ),
              ),
              FilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: Text(t.diagnosticApprove),
              ),
            ],
          ),
        );
        if (accepted != true || !mounted) return;
        report = preview;
      }
      final ok = await widget.chat.decide(
        widget.message,
        approvedReport: report,
      );
      if (!ok && mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(t.diagnosticResponseFailed)));
        await widget.chat.refresh();
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = S.of(context);
    final decision = widget.chat.decisionFor(widget.message);
    final disabled = busy || widget.chat.sending != null;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          t.diagnosticRequest,
          style: Theme.of(context).textTheme.titleSmall,
        ),
        Text(_purpose(t)),
        if (decision == 'pending' && widget.message.levels.isNotEmpty)
          Wrap(
            spacing: 8,
            children: [
              FilledButton.tonal(
                onPressed: disabled ? null : () => _answer(review: true),
                child: Text(t.diagnosticReview),
              ),
              TextButton(
                onPressed: disabled ? null : () => _answer(review: false),
                child: Text(t.diagnosticDecline),
              ),
            ],
          ),
        if (decision == 'approved') Text(t.diagnosticSent),
        if (decision == 'declined') Text(t.diagnosticDeclined),
      ],
    );
  }
}
