import 'package:flutter/material.dart';

import '../../l10n/strings.dart';

class EntryBannerDialog extends StatelessWidget {
  const EntryBannerDialog({super.key, this.text, this.imageUrl});
  final String? text;
  final String? imageUrl;

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    return AlertDialog(
      title: Text(s.entryBannerTitle, textAlign: TextAlign.center),
      scrollable: true,
      content: Column(mainAxisSize: MainAxisSize.min, children: [
        if (imageUrl != null)
          ConstrainedBox(constraints: const BoxConstraints(maxHeight: 260),
            child: Image.network(imageUrl!, cacheWidth: 1080, fit: BoxFit.contain,
              semanticLabel: s.announcementImage,
              errorBuilder: (context, error, stack) =>
                  text?.isNotEmpty == true ? const SizedBox.shrink() : Text(s.imageLoadFailed))),
        if (text?.isNotEmpty == true)
          Padding(padding: EdgeInsets.only(top: imageUrl == null ? 0 : 12),
              child: Text(text!, textAlign: TextAlign.center)),
      ]),
      actions: [
        FilledButton(onPressed: () => Navigator.pop(context),
            child: Text(MaterialLocalizations.of(context).closeButtonLabel)),
      ],
    );
  }
}
