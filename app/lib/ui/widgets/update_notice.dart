import 'package:flutter/material.dart';

import '../../l10n/strings.dart';
import '../../services/app_update_service.dart';
import 'app_update_button.dart';

Future<void> openUpdateDialog(BuildContext context, String url, {String? version}) async {
  if (!AppUpdateService.canDownload(url)) return;
  await showDialog<void>(
    context: context,
    builder: (context) => Dialog(
      insetPadding: const EdgeInsets.symmetric(horizontal: 24, vertical: 20),
      child: UpdateNotice(version: version, url: url,
          onLater: () => Navigator.of(context).pop()),
    ),
  );
}

class UpdateNotice extends StatelessWidget {
  const UpdateNotice({super.key, this.version, required this.url, this.onLater, this.onRetry});

  final String? version;
  final String? url;
  final VoidCallback? onLater;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    final colors = Theme.of(context).colorScheme;
    final persian = Localizations.localeOf(context).languageCode == 'fa';
    return ConstrainedBox(
      constraints: const BoxConstraints(maxWidth: 420),
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(24, 24, 24, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Align(alignment: AlignmentDirectional.centerStart, child: DecoratedBox(
            decoration: BoxDecoration(color: colors.primaryContainer, borderRadius: BorderRadius.circular(14)),
            child: Padding(padding: const EdgeInsets.all(12),
              child: Icon(Icons.system_update_alt_rounded, color: colors.onPrimaryContainer, size: 28)),
          )),
          const SizedBox(height: 16),
          Text(s.updateTitle(version), style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: 8),
          Text(onLater == null ? s.updateRequired : s.updateDownloadInfo,
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: colors.onSurfaceVariant, height: 1.5)),
          const SizedBox(height: 20),
          if (url != null)
            AppUpdateButton(key: ValueKey(url), url: url!)
          else
            Text(persian ? 'لینک دانلود هنوز آماده نیست.' : 'The download link is not ready yet.'),
          if (onLater != null)
            TextButton(onPressed: onLater, child: Text(s.updateLater))
          else if (onRetry != null)
            TextButton(onPressed: onRetry, child: Text(s.retry)),
        ]),
      ),
    );
  }
}

class UpdateAppBarButton extends StatelessWidget {
  const UpdateAppBarButton({super.key, required this.onPressed});

  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    return Center(child: Tooltip(message: s.updateAvailable, child:
      MediaQuery.textScalerOf(context).scale(14) > 19 || MediaQuery.sizeOf(context).width < 320
          ? IconButton(onPressed: onPressed, icon: const Icon(Icons.system_update_alt_rounded))
          : TextButton.icon(onPressed: onPressed, icon: const Icon(Icons.system_update_alt_rounded, size: 17),
              label: Text(s.updateShort), style: TextButton.styleFrom(padding: const EdgeInsets.symmetric(horizontal: 6))),
    ));
  }
}
