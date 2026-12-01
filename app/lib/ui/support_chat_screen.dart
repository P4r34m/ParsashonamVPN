import 'dart:async';

import 'package:flutter/material.dart';

import '../l10n/strings.dart';
import '../services/support_chat.dart';
import 'widgets/support_diagnostic_request.dart';

class SupportChatScreen extends StatefulWidget {
  const SupportChatScreen({super.key, required this.chat});
  final SupportChat chat;

  @override
  State<SupportChatScreen> createState() => _SupportChatScreenState();
}

class _SupportChatScreenState extends State<SupportChatScreen>
    with WidgetsBindingObserver {
  final draft = TextEditingController();
  Timer? timer;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _listen();
  }

  void _listen() {
    timer?.cancel();
    unawaited(widget.chat.refresh());
    timer = Timer.periodic(const Duration(seconds: 10), (_) {
      if (ModalRoute.isCurrentOf(context) == true) {
        unawaited(widget.chat.refresh());
      }
    });
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      _listen();
    } else {
      timer?.cancel();
    }
  }

  @override
  void dispose() {
    timer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    draft.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final text = draft.text.trim();
    if (text.isEmpty) return;
    if (text.runes.length > 3000 ||
        RegExp(r'[\x00-\x08\x0B\x0C\x0E-\x1F]').hasMatch(text)) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(S.of(context).supportInvalid)));
      return;
    }
    final saved = await widget.chat.send(text);
    if (!mounted) return;
    if (saved && draft.text.trim() == text) draft.clear();
    if (!saved) {
      ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(S.of(context).supportSaveError)));
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = S.of(context);
    final chat = widget.chat;
    return AnimatedBuilder(
        animation: chat,
        builder: (context, _) {
          final rows = chat.messages.reversed.toList();
          return Scaffold(
            appBar: AppBar(title: Text(t.supportTitle)),
            body: SafeArea(
                child: Column(children: [
              if (chat.refreshFailed)
                Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                  Flexible(child: Text(t.supportLoadError)),
                  TextButton(
                      onPressed: chat.busy ? null : () => chat.refresh(),
                      child: Text(t.retry)),
                ]),
              Expanded(
                  child: rows.isEmpty
                      ? Center(
                          child: Padding(
                              padding: const EdgeInsets.all(28),
                              child: chat.busy && chat.alias == null
                                  ? const CircularProgressIndicator()
                                  : Text(t.supportEmpty,
                                      textAlign: TextAlign.center)))
                      : ListView.builder(
                          reverse: true,
                          padding: const EdgeInsets.symmetric(
                              horizontal: 14, vertical: 8),
                          itemCount: rows.length + (chat.hasOlder ? 1 : 0),
                          itemBuilder: (context, i) {
                            if (i == rows.length) {
                              return Center(
                                  child: TextButton(
                                      onPressed:
                                          chat.busy || chat.sending != null
                                              ? null
                                              : () => chat.refresh(older: true),
                                      child: Text(t.supportOlder)));
                            }
                            final m = rows[i];
                            final colors = Theme.of(context).colorScheme;
                            final local = m.at.toLocal();
                            final loc = MaterialLocalizations.of(context);
                            final stamp =
                                '${loc.formatShortDate(local)} · ${loc.formatTimeOfDay(TimeOfDay.fromDateTime(local))}';
                            return Align(
                              alignment: m.mine
                                  ? AlignmentDirectional.centerEnd
                                  : AlignmentDirectional.centerStart,
                              child: Container(
                                constraints: BoxConstraints(
                                    maxWidth:
                                        MediaQuery.sizeOf(context).width * .80),
                                margin: const EdgeInsets.symmetric(vertical: 4),
                                padding: const EdgeInsets.all(12),
                                decoration: BoxDecoration(
                                    color: m.mine
                                        ? colors.primaryContainer
                                        : colors.surfaceContainerHigh,
                                    borderRadius: BorderRadius.circular(16)),
                                child: Column(
                                    crossAxisAlignment:
                                        CrossAxisAlignment.start,
                                    mainAxisSize: MainAxisSize.min,
                                    children: [
                                      Text(
                                          m.mine ? t.supportYou : t.supportTeam,
                                          style: Theme.of(context)
                                              .textTheme
                                              .labelMedium),
                                      if (!m.mine && m.kind == 'diagnostic_request' && m.requestId != null)
                                        SupportDiagnosticRequest(key: ValueKey(m.requestId), chat: chat, message: m)
                                      else
                                        SelectableText(m.text),
                                      Text(stamp,
                                          style: Theme.of(context)
                                              .textTheme
                                              .labelSmall),
                                      if (m.id == null &&
                                          chat.sending == m.clientId)
                                        const LinearProgressIndicator(),
                                      if (m.id == null &&
                                          chat.sending != m.clientId)
                                        Wrap(
                                            crossAxisAlignment:
                                                WrapCrossAlignment.center,
                                            children: [
                                              Text(t.supportUnsent),
                                              TextButton(
                                                  onPressed: chat.sending !=
                                                          null
                                                      ? null
                                                      : () => chat.send(m.text,
                                                          retryId: m.clientId),
                                                  child: Text(t.retry)),
                                            ]),
                                    ]),
                              ),
                            );
                          })),
              Padding(
                  padding: const EdgeInsets.fromLTRB(12, 4, 12, 8),
                  child: Row(children: [
                    Expanded(
                        child: TextField(
                            controller: draft,
                            minLines: 1,
                            maxLines: 4,
                            maxLength: 3000,
                            decoration: InputDecoration(
                                hintText: t.supportHint, counterText: ''))),
                    ValueListenableBuilder<TextEditingValue>(
                        valueListenable: draft,
                        builder: (context, value, _) => IconButton.filled(
                            tooltip: t.supportSend,
                            onPressed: chat.sending != null ||
                                    value.text.trim().isEmpty
                                ? null
                                : _send,
                            icon: const Icon(Icons.send_rounded))),
                  ])),
            ])),
          );
        });
  }
}
