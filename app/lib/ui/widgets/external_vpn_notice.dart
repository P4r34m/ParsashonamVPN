import 'package:flutter/material.dart';

import '../../l10n/strings.dart';

class ExternalVpnNotice extends StatefulWidget {
  const ExternalVpnNotice({
    super.key,
    required this.check,
    required this.onContinue,
  });

  final Future<bool?> Function() check;
  final VoidCallback onContinue;

  @override
  State<ExternalVpnNotice> createState() => _ExternalVpnNoticeState();
}

class _ExternalVpnNoticeState extends State<ExternalVpnNotice> {
  bool _checking = false;
  bool _attempted = false;
  bool? _active;

  Future<void> _check() async {
    if (_checking) return;
    setState(() => _checking = true);
    final active = await widget.check();
    if (!mounted) return;
    setState(() {
      _checking = false;
      _attempted = true;
      _active = active;
    });
  }

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    const amber = Color(0xFFFFC66B);
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) widget.onContinue();
      },
      child: Scaffold(
        body: SafeArea(
          child: Center(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(24),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 400),
                child: DecoratedBox(
                  decoration: BoxDecoration(
                    color: Theme.of(context).colorScheme.surfaceContainerHigh,
                    border: Border.all(color: amber.withValues(alpha: .6)),
                    borderRadius: BorderRadius.circular(24),
                  ),
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        const Center(
                          child: CircleAvatar(
                            radius: 30,
                            backgroundColor: Color(0xFF453623),
                            child: Icon(
                              Icons.warning_amber_rounded,
                              size: 34,
                              color: amber,
                            ),
                          ),
                        ),
                        const SizedBox(height: 16),
                        Semantics(
                          header: true,
                          child: Text(
                            s.externalVpnTitle,
                            textAlign: TextAlign.center,
                            style: Theme.of(
                              context,
                            ).textTheme.headlineSmall?.copyWith(color: amber),
                          ),
                        ),
                        const SizedBox(height: 12),
                        Text(s.externalVpnHint, textAlign: TextAlign.center),
                        if (_attempted && _active != false) ...[
                          const SizedBox(height: 12),
                          Semantics(
                            liveRegion: true,
                            child: Text(
                              _active == true ? s.vpnStillOn : s.vpnCheckFailed,
                              textAlign: TextAlign.center,
                              style: const TextStyle(color: amber),
                            ),
                          ),
                        ],
                        const SizedBox(height: 24),
                        FilledButton.icon(
                          onPressed: _checking ? null : _check,
                          icon: _checking
                              ? const SizedBox.square(
                                  dimension: 18,
                                  child: CircularProgressIndicator(
                                    strokeWidth: 2,
                                  ),
                                )
                              : const Icon(Icons.refresh),
                          label: Text(s.checkVpn),
                        ),
                        TextButton(
                          onPressed: widget.onContinue,
                          child: Text(s.continueWithVpn),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
