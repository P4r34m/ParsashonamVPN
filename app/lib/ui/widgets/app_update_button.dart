import 'package:dio/dio.dart';
import 'package:flutter/material.dart';

import '../../l10n/strings.dart';
import '../../services/app_update_service.dart';

class AppUpdateButton extends StatefulWidget {
  const AppUpdateButton({super.key, required this.url, this.readSize = AppUpdateService.downloadSize});

  final String url;
  final Future<int?> Function(String url, CancelToken cancelToken) readSize;

  @override
  State<AppUpdateButton> createState() => _AppUpdateButtonState();
}

class _AppUpdateButtonState extends State<AppUpdateButton> {
  final _sizeRequest = CancelToken();
  late final _size = widget.readSize(widget.url, _sizeRequest);
  CancelToken? _download;
  bool _busy = false;
  bool _ready = false;
  double? _progress;
  String? _message;

  Future<void> _update() async {
    final persian = Localizations.localeOf(context).languageCode == 'fa';
    setState(() {
      _busy = true;
      _message = null;
      _progress = null;
    });
    try {
      if (!_ready) {
        final token = _download = CancelToken();
        await AppUpdateService.download(widget.url, (received, total) {
          if (mounted && total > 0) {
            setState(() => _progress = received / total);
          }
        }, token);
        _download = null;
        if (!mounted) return;
        _ready = true;
      }
      final installerOpened = await AppUpdateService.install();
      if (!installerOpened) {
        _message = persian
            ? 'اجازهٔ نصب از این برنامه را فعال کنید، برگردید و روی نصب بزنید.'
            : 'Allow installs from this app, return, and tap Install.';
      }
    } catch (_) {
      _ready = false;
      _message = persian
          ? 'دریافت یا نصب نسخه انجام نشد. دوباره تلاش کنید.'
          : 'Could not download or open the update. Please try again.';
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  void dispose() {
    _sizeRequest.cancel();
    _download?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final persian = Localizations.localeOf(context).languageCode == 'fa';
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        FutureBuilder<int?>(
          future: _size,
          builder: (context, snapshot) {
            final s = S.of(context);
            final size = snapshot.data;
            return Text(
              snapshot.connectionState != ConnectionState.done
                  ? s.checkingUpdateSize
                  : size == null ? s.unknownUpdateSize : s.updateSize(size),
              textAlign: TextAlign.center,
              style: Theme.of(context).textTheme.labelLarge,
            );
          },
        ),
        const SizedBox(height: 8),
        FilledButton.icon(
          onPressed: _busy ? null : _update,
          icon: Icon(_ready ? Icons.system_update : Icons.download),
          label: Text(_busy && !_ready
              ? (persian ? 'در حال دانلود…' : 'Downloading…')
              : _ready
              ? (persian ? 'نصب' : 'Install')
              : (persian ? 'دانلود به‌روزرسانی' : 'Download update')),
        ),
        if (_busy) ...[
          const SizedBox(height: 8),
          LinearProgressIndicator(value: _progress?.clamp(0.0, 1.0).toDouble()),
          if (_progress != null) Text('${(_progress! * 100).round()}%'),
        ],
        if (_message != null) Text(_message!, textAlign: TextAlign.center),
      ],
    );
  }
}
