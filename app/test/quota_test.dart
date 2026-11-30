import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/l10n/strings.dart';
import 'package:freevpn/models/quota_status.dart';
import 'package:freevpn/services/app_failure.dart';
import 'package:freevpn/state/app_state.dart';
import 'package:freevpn/ui/widgets/quota_card.dart';
import 'package:provider/provider.dart';

class _QuotaApp extends ChangeNotifier implements AppState {
  _QuotaApp(this.quota);

  @override
  final QuotaStatus quota;

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

void main() {
  testWidgets('quota card shows all amounts and the time together', (tester) async {
    const gib = 1024 * 1024 * 1024;
    final app = _QuotaApp(QuotaStatus(
      enabled: true,
      available: true,
      subVersion: 1,
      usedBytes: gib,
      limitBytes: 5 * gib,
      remainingBytes: 4 * gib,
      usagePercent: 20,
      expiresAt: DateTime.now().add(const Duration(days: 2, hours: 23, minutes: 30)),
    ));
    await tester.pumpWidget(MaterialApp(
      home: Scaffold(
        body: ChangeNotifierProvider<AppState>.value(
          value: app,
          child: const Align(
            alignment: Alignment.topCenter,
            child: SizedBox(width: 340, child: QuotaCard()),
          ),
        ),
      ),
    ));

    expect(find.text(S.en.quotaTotalLabel), findsOneWidget);
    expect(find.text(S.en.quotaUsedLabel), findsOneWidget);
    expect(find.text(S.en.quotaLeftLabel), findsOneWidget);
    expect(find.text(S.en.bytes(5 * gib)), findsOneWidget);
    expect(find.text(S.en.bytes(gib)), findsOneWidget);
    expect(find.text(S.en.bytes(4 * gib)), findsOneWidget);
    expect(find.text('Expires in 2 days and 23 hours'), findsOneWidget);
    expect(tester.takeException(), isNull);

    await tester.pumpWidget(const SizedBox());
    app.dispose();
  });


  group('QuotaStatus.fromJson', () {
    test('پاسخ کاملِ /quota', () {
      final q = QuotaStatus.fromJson({
        'enabled': true,
        'available': true,
        'sub_version': 3,
        'quota': {
          'status': 'active',
          'used_bytes': 1073741824,
          'limit_bytes': 5368709120,
          'remaining_bytes': 4294967296,
          'usage_percent': 20,
          'expires_at': '2026-10-21T10:00:00+00:00',
        },
        'ads': {'reward_bytes': 524288000, 'left_today': 2},
      });

      expect(q.subVersion, 3);
      expect(q.remainingBytes, 4294967296);
      expect(q.isExhausted, isFalse);
      expect(q.canWatchAd, isTrue);
      expect(q.expiresAt, isNotNull);
    });

    test('حجمِ تمام‌شده و سقفِ پرِ تبلیغ', () {
      final q = QuotaStatus.fromJson({
        'enabled': true,
        'available': true,
        'sub_version': 0,
        'quota': {'status': 'limited', 'used_bytes': 10, 'limit_bytes': 10, 'usage_percent': 100},
        'ads': {'reward_bytes': 100, 'left_today': 0},
      });
      expect(q.isExhausted, isTrue);
      expect(q.canWatchAd, isFalse);
    });

    test('پنل قطع = «نامعلوم»، نه «تمام شد»', () {
      final q = QuotaStatus.fromJson({'enabled': true, 'available': false, 'sub_version': 1});
      expect(q.available, isFalse);
      expect(q.isExhausted, isFalse);
      expect(q.canWatchAd, isFalse);
    });

    test('نامحدود و بی‌سقفِ تبلیغ', () {
      final q = QuotaStatus.fromJson({
        'enabled': true,
        'available': true,
        'sub_version': 0,
        'quota': {'status': 'active', 'used_bytes': 5, 'limit_bytes': null},
        'ads': {'reward_bytes': 100, 'left_today': null},
      });
      expect(q.isUnlimited, isTrue);
      expect(q.canWatchAd, isTrue);
    });
  });

  group('S.bytes', () {
    test('فارسی با ارقام فارسی و ممیز فارسی', () {
      expect(S.fa.bytes(524288000), '۵۰۰ مگ');
      expect(S.fa.bytes(5368709120), '۵ گیگ');
      expect(S.fa.bytes(1610612736), '۱٫۵ گیگ');
    });

    test('انگلیسی', () {
      expect(S.en.bytes(524288000), '500 MB');
      expect(S.en.bytes(1610612736), '1.5 GB');
    });
  });

  group('کدهای تازه‌ی سرور', () {
    AppFailure fromApi(int status, String code) => AppFailure.from(DioException(
          requestOptions: RequestOptions(path: '/api/v1/configs'),
          type: DioExceptionType.badResponse,
          response: Response(
            requestOptions: RequestOptions(path: '/api/v1/configs'),
            statusCode: status,
            data: utf8.encode(jsonEncode({'error': code})),
          ),
        ));

    test('403 quota_exhausted', () {
      final f = fromApi(403, 'quota_exhausted');
      expect(f.kind, FailureKind.quotaExhausted);
      expect(f.action, FailureAction.none, reason: 'تلاش دوباره بی‌فایده است؛ راهش تبلیغ است');
      expect(f.message(S.fa), contains('تبلیغ'));
    });

    test('403 device_disabled و subscription_inactive', () {
      expect(fromApi(403, 'device_disabled').kind, FailureKind.deviceDisabled);
      expect(fromApi(403, 'subscription_inactive').kind, FailureKind.subscriptionInactive);
    });
  });
}
