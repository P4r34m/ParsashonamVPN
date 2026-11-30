import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../l10n/strings.dart';
import '../../models/quota_status.dart';
import '../../state/app_state.dart';

class QuotaCard extends StatefulWidget {
  const QuotaCard({super.key});

  @override
  State<QuotaCard> createState() => _QuotaCardState();
}

class _QuotaCardState extends State<QuotaCard> {
  Timer? _timer;

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final app = context.watch<AppState>();
    final q = app.quota;
    final s = S.of(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final available = q != null && q.enabled && q.available;
    final remaining = available && !q.isOnHold && !q.isInactive
        ? q.expiresAt?.difference(DateTime.now()) : null;
    _timer?.cancel();
    if (remaining != null && remaining > Duration.zero) {
      final step = remaining.inDays > 0 ? Duration.millisecondsPerHour
          : remaining.inMinutes > 0 ? Duration.millisecondsPerMinute
          : Duration.millisecondsPerSecond;
      _timer = Timer(Duration(milliseconds: remaining.inMilliseconds % step + 1),
          () => setState(() {}));
    }
    final limit = q?.limitBytes;
    final left = limit == null ? null : (q!.remainingBytes ?? limit - q.usedBytes).clamp(0, limit);
    final dataPercent = available && limit != null && limit > 0 ? left! * 100 / limit : null;
    final lowData = dataPercent != null && dataPercent <= 20;
    final lowTime = remaining != null && remaining <= const Duration(days: 1);
    final ended = available && (q.isInactive || q.isExhausted || (remaining != null && remaining <= Duration.zero));
    final critical = ended || (dataPercent != null && dataPercent <= 5)
        || (remaining != null && remaining <= const Duration(hours: 6));
    final warning = critical || lowData || lowTime;
    final accent = !available ? scheme.onSurfaceVariant
        : critical ? scheme.error
        : warning ? const Color(0xFFF5B84B)
        : const Color(0xFF60D5A7);

    return Container(
      margin: const EdgeInsets.fromLTRB(16, 12, 16, 0),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: accent.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(16),
        border:
            Border.all(color: accent.withValues(alpha: warning ? 0.6 : 0.2)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Icon(Icons.data_usage_rounded, color: accent, size: 20),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  s.quotaTitle,
                  style: theme.textTheme.titleSmall
                      ?.copyWith(fontWeight: FontWeight.w600),
                ),
              ),
              if (available) ...[
                const SizedBox(width: 8),
                Flexible(
                  child: DefaultTextStyle.merge(
                    style: theme.textTheme.labelMedium?.copyWith(color: accent),
                    child: q.isInactive
                        ? Text(s.quotaInactiveTitle)
                        : q.isOnHold
                            ? Text(s.quotaOnHold)
                            : q.expiresAt == null
                                ? Text(s.quotaNoExpiry)
                                : Text(s.quotaExpiresIn(remaining!)),
                  ),
                ),
              ],
            ],
          ),
          const SizedBox(height: 8),
          if (!available)
            Text(q?.enabled == false ? s.quotaNotProvided : s.quotaUnavailable)
          else ...[
            Wrap(
              spacing: 16,
              runSpacing: 8,
              alignment: WrapAlignment.spaceBetween,
              children: [
                _amount(context, s.quotaTotalLabel,
                    q.isUnlimited ? s.quotaUnlimited : s.bytes(q.limitBytes!)),
                _amount(context, s.quotaUsedLabel, s.bytes(q.usedBytes)),
                _amount(
                    context,
                    s.quotaLeftLabel,
                    q.isUnlimited
                        ? s.quotaUnlimited
                        : s.bytes(left ?? 0)),
              ],
            ),
            if (!q.isUnlimited) ...[
              const SizedBox(height: 8),
              LinearProgressIndicator(
                value: dataPercent == null ? 0 : (100 - dataPercent) / 100,
                minHeight: 5,
                borderRadius: BorderRadius.circular(4),
                color: accent,
                backgroundColor: accent.withValues(alpha: 0.15),
              ),
            ],
            if (!ended && (lowData || lowTime)) ...[
              const SizedBox(height: 8),
              Text(lowData && lowTime ? s.lowQuotaAndTime : lowData ? s.lowQuota : s.lowTime,
                  style: theme.textTheme.labelMedium?.copyWith(color: accent)),
            ],
            if (q.isExhausted) ...[
              const SizedBox(height: 8),
              Text(s.quotaExhaustedTitle, style: TextStyle(color: accent)),
            ],
            if (q.rewardBytes > 0 && app.ads.enabled && !q.isInactive) ...[
              const SizedBox(height: 8),
              _adButton(context, app, q, s),
            ],
          ],
        ],
      ),
    );
  }

  Widget _amount(BuildContext context, String label, String value) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: theme.textTheme.labelSmall),
        Text(value, style: theme.textTheme.titleSmall),
      ],
    );
  }

  Widget _adButton(BuildContext context, AppState app, QuotaStatus q, S s) {
    if (!q.canWatchAd) {
      return Text(s.adsCapReached,
          textAlign: TextAlign.center,
          style: Theme.of(context).textTheme.bodySmall);
    }
    final label = s.watchAdForData(s.bytes(q.rewardBytes));
    final left = q.adsLeftToday;

    return FilledButton.tonalIcon(
      // هم‌زمان با اتصال نه: هر دو تبلیغِ تمام‌صفحه نشان می‌دهند
      onPressed:
          app.watchingAd || app.busy ? null : () => _watch(context, app, q, s),
      icon: app.watchingAd
          ? const SizedBox(
              width: 18,
              height: 18,
              child: CircularProgressIndicator(strokeWidth: 2))
          : const Icon(Icons.ondemand_video_rounded),
      label: Text(left == null ? label : '$label · ${s.adsLeftToday(left)}'),
    );
  }

  Future<void> _watch(
      BuildContext context, AppState app, QuotaStatus q, S s) async {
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
