import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../l10n/strings.dart';

enum _ShareChoice { apk, link }

Future<void> shareApp(BuildContext context, String? publishedUrl) async {
  final s = S.of(context);
  final uri = Uri.tryParse(publishedUrl ?? '');
  final hasLink =
      uri != null &&
      uri.scheme == 'https' &&
      uri.host.isNotEmpty &&
      uri.userInfo.isEmpty;
  final choice = await showModalBottomSheet<_ShareChoice>(
    context: context,
    showDragHandle: true,
    builder: (sheet) => SafeArea(
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(s.shareApp, style: Theme.of(sheet).textTheme.titleLarge),
            ListTile(
              leading: const Icon(Icons.android),
              title: Text(s.shareApk),
              onTap: () => Navigator.pop(sheet, _ShareChoice.apk),
            ),
            ListTile(
              leading: const Icon(Icons.link),
              title: Text(s.shareLink),
              subtitle: hasLink ? null : Text(s.shareNoLink),
              enabled: hasLink,
              onTap: hasLink
                  ? () => Navigator.pop(sheet, _ShareChoice.link)
                  : null,
            ),
          ],
        ),
      ),
    ),
  );
  if (choice == null || !context.mounted) return;
  final messenger = ScaffoldMessenger.of(context);
  const channel = MethodChannel('freevpn/app_update');
  try {
    if (choice == _ShareChoice.apk) {
      await channel.invokeMethod<void>('shareApk');
    } else {
      await channel.invokeMethod<void>('shareLink', {'url': publishedUrl});
    }
  } on PlatformException catch (e) {
    messenger.showSnackBar(
      SnackBar(
        content: Text(e.code == 'SPLIT_INSTALL' ? s.shareSplit : s.shareFailed),
      ),
    );
  } on MissingPluginException {
    messenger.showSnackBar(SnackBar(content: Text(s.shareFailed)));
  }
}
