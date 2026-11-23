import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../l10n/strings.dart';
import '../../models/quota_status.dart';
import '../../state/app_state.dart';

/// کارتِ سهمیه: حجمِ باقی‌مانده، زمانِ تمدید و دکمه‌ی «حجم در ازای تبلیغ».
///
/// فقط وقتی دیده می‌شود که پنل روشن است و جواب داده؛ «نامعلوم» (پنل قطع) را
/// به‌عنوان «تمام شد» نشان نمی‌دهیم.
class QuotaCard extends StatelessWidget {
  const QuotaCard({super.key});

  @override
  Widget build(BuildContext context) {
    final app = context.watch<AppState>();
    final q = app.quota;
    if (q == null || !q.enabled || !q.available) return const SizedBox.shrink();

    final s = S.of(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final exhausted = q.isExhausted || q.isInactive;
    final accent = exhausted ? scheme.error : scheme.primary;

    return Container(
      margin: const EdgeInsets.fromLTRB(16, 12, 16, 0),
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
      decoration: BoxDecoration(
        color: accent.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: accent.withValues(alpha: exhausted ? 0.6 : 0.2)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Icon(
                q.isInactive ? Icons.block_rounded : (exhausted ? Icons.data_usage_rounded : Icons.data_saver_on_rounded),
                color: accent,
                size: 20,
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  _headline(s, q),
                  style: theme.textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w600),
                ),
              ),
              if (_subline(s, q) case final sub?)
                Text(sub, style: theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
            ],
          ),
          if (!q.isUnlimited && !q.isInactive) ...[
            const SizedBox(height: 10),
            ClipRRect(
              borderRadius: BorderRadius.circular(4),
              child: LinearProgressIndicator(
                value: (q.usagePercent / 100).clamp(0.0, 1.0),
                minHeight: 6,
                color: accent,
                backgroundColor: accent.withValues(alpha: 0.15),
              ),
            ),
            const SizedBox(height: 6),
            Text(
              s.quotaUsed(s.bytes(q.usedBytes), s.bytes(q.limitBytes ?? 0)),
              style: theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
          ],
          // تبلیغ کاربرِ منقضی/غیرفعال را فعال نمی‌کند؛ دکمه‌اش فقط سهمیه‌ی روز را هدر می‌داد
          if (q.rewardBytes > 0 && app.ads.enabled && !q.isInactive) ...[
            const SizedBox(height: 10),
            _adButton(context, app, q, s),
          ],
        ],
      ),
    );
  }

  String _headline(S s, QuotaStatus q) {
    if (q.isInactive) return s.quotaInactiveTitle;
    if (q.isExhausted) return s.quotaExhaustedTitle;
    if (q.isUnlimited) return s.quotaUnlimited;
    return s.quotaLeft(s.bytes(q.remainingBytes ?? 0));
  }

  String? _subline(S s, QuotaStatus q) {
    if (q.isInactive) return null;
    if (q.isOnHold) return s.quotaOnHold;
    final at = q.expiresAt;
    if (at == null) return null;
    return s.quotaRenewsIn(at.difference(DateTime.now()).inDays);
  }

  Widget _adButton(BuildContext context, AppState app, QuotaStatus q, S s) {
    if (!q.canWatchAd) {
      return Text(s.adsCapReached,
          textAlign: TextAlign.center, style: Theme.of(context).textTheme.bodySmall);
    }
    final label = s.watchAdForData(s.bytes(q.rewardBytes));
    final left = q.adsLeftToday;

    return FilledButton.tonalIcon(
      // هم‌زمان با اتصال نه: هر دو تبلیغِ تمام‌صفحه نشان می‌دهند
      onPressed: app.watchingAd || app.busy ? null : () => _watch(context, app, q, s),
      icon: app.watchingAd
          ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
          : const Icon(Icons.ondemand_video_rounded),
      label: Text(left == null ? label : '$label · ${s.adsLeftToday(left)}'),
    );
  }

  Future<void> _watch(BuildContext context, AppState app, QuotaStatus q, S s) async {
    final messenger = ScaffoldMessenger.of(context);
    final result = await app.watchAdForData();
    final text = switch (result) {
      AdRewardResult.granted => s.adRewardAdded(s.bytes(q.rewardBytes)),
      AdRewardResult.pending => s.adRewardPending,
      AdRewardResult.notEarned => s.adNotFinished,
      AdRewardResult.unavailable => s.adUnavailable,
      // خطای شبکه/سرور را خودِ AppState با FailureNotices نشان داده است
      AdRewardResult.failed || AdRewardResult.busy => null,
    };
    if (text != null) {
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(SnackBar(content: Text(text)));
    }
  }
}
