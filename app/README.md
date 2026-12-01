# FreeVPN — اپ Flutter

اپ کامل: امنیت/رمزگشایی + اتصال v2ray + پینگ سمت کلاینت (سریع‌ترین/دستی) + UI فارسی RTL + AdMob.
`flutter analyze` روی کل `lib/` **بدون خطا** پاس می‌شود.

## ساختار

```
lib/
├─ main.dart                 راه‌اندازی: sodium، manifest، dio، سرویس‌ها، Provider، MaterialApp (RTL)
├─ config.dart               apiBaseUrl، پین‌های TLS، نسخه
├─ theme.dart                تم تیره M3
├─ models/remote_settings.dart
├─ security/
│  ├─ config_envelope.dart       رمزگشایی double-DH (متناظر ConfigEnvelope.php)
│  ├─ vpn_manifest.dart          کلید عمومی امبدشده (assets/manifest.json)
│  ├─ device_signer.dart         امضای StrongBox (کانال Kotlin) ← production
│  ├─ software_device_signer.dart امضای نرم‌افزاری ← فقط dev/امولاتور
│  ├─ integrity_provider.dart    توکن Play Integrity
│  ├─ cert_pinning.dart          Dio + pinning
│  └─ secure_config_client.dart  enroll → fetch → decrypt
├─ services/
│  ├─ vpn_connection_service.dart  رَپر flutter_v2ray (اتصال/وضعیت/delay)
│  ├─ ping_service.dart            تست تأخیر موازی + مرتب‌سازی
│  ├─ settings_service.dart        دریافت /settings + مقایسه‌ی نسخه
│  └─ ads_service.dart             بنر/اینترستیشیال/ریواردد
├─ state/app_state.dart      ChangeNotifier مرکزی
└─ ui/                        splash/home/serverlist/settings + گیت آپدیت/نگهداری
```

## ساخت و اجرا

> ⚠️ این شبکه به `storage.googleapis.com` دسترسی ندارد. برای دریافت artifactهای Flutter از
> **میرر** استفاده کن (روی همین ماشین تست‌شده):

```bash
export FLUTTER_STORAGE_BASE_URL=https://storage.flutter-io.cn
export PUB_HOSTED_URL=https://pub.flutter-io.cn

flutter pub get
flutter analyze                # پاک است
# اجرا روی امولاتور/دستگاه (backend را جدا بالا بیاور):
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000
```

- **امولاتور:** هاست سرور از داخل امولاتور اندروید = `10.0.2.2`.
- **امضا:** به‌صورت پیش‌فرض `main.dart` از `StrongBoxDeviceSigner` استفاده می‌کند (نیازمند دستگاه/امولاتور با Keystore).
  برای تست ساده‌تر می‌توانی در `main.dart` موقتاً `SoftwareDeviceSigner()` بگذاری (فقط dev).
- **manifest:** `assets/manifest.json` باید با خروجی `php artisan vpn:manifest` سرور یکی باشد.

## APK/انتشار

شناسهٔ بستهٔ Parsashonam VPN در اندروید `com.parsashonam.vpn` است. این بسته جدا از نسخه‌های `com.freevpn.freevpn` نصب می‌شود و داده‌های محلی خودش را دارد. APK هر بسته را فقط در مسیر به‌روزرسانی همان بسته منتشر کنید. در صورت استفاده از Play Integrity، مقدار `VPN_ANDROID_PACKAGE` در بک‌اند مربوط به هر بسته باید با شناسهٔ ثبت‌شدهٔ آن در گوگل یکسان باشد.

ساخت APK نیازمند Android SDK (cmdline-tools + platform + build-tools) است که روی این ماشین نصب نیست.
پس از نصب Android SDK:

```bash
flutter build apk --release --dart-define=API_BASE_URL=https://api.example.com
```

قبل از انتشار در پلی‌استور: privacy policy، شناسه‌های واقعی AdMob (در `AndroidManifest.xml` و پنل)،
و فاز ۳ امنیت (Play Integrity + `VPN_REQUIRE_SIGNATURE=true`). اپ VPN بازبینی دستی می‌شود.

## کلید StrongBox (Kotlin)

پیاده‌سازی شده در `android/app/src/main/kotlin/com/freevpn/freevpn/MainActivity.kt`
(کانال `freevpn/strongbox`): تولید کلید P-256 غیرقابل‌استخراج + امضای DER سازگار با `openssl_verify` سرور.

## بروزرسانی از داخل اپ اندروید

- در پنل FreeVPN، در بخش «بروزرسانی اپ»، «آخرین نسخه» را برابر versionName فایل APK و «لینک دانلود» را برابر نشانی مستقیم HTTPS همان فایل بگذارید. لینک باید خود فایل را با پاسخ ۲۰۰ برگرداند.
- برای پیشنهاد اختیاری، «اجبار به نصب آخرین نسخه» را خاموش بگذارید و «حداقل نسخهٔ مجاز» را بالاتر از نسخهٔ فعلی کاربران نبرید. برای اجبار همهٔ نسخه‌های قدیمی، گزینه را روشن کنید. برای اجبار نسخه‌های قبل از یک نسخهٔ خاص، فقط حداقل نسخهٔ مجاز را بالا ببرید.
- اولین نسخه‌ای که دانلود درون‌برنامه‌ای دارد باید یک‌بار نصب شود. برای تست، ابتدا نسخهٔ ۱٫۰٫۱ با کد ساخت ۲ را نصب کنید، سپس APK با شمارهٔ نسخه و کد ساخت بالاتر بسازید و آن را در پنل اعلام کنید.
- اندروید برای نصب روی نسخهٔ قبلی به شناسهٔ بسته و گواهی امضای یکسان و versionCode بالاتر نیاز دارد. روی سیستم بیلد می‌توان تنظیمات keystore موجود را در فایل محلی `android/key.properties` با کلیدهای `storeFile`، `storePassword`، `keyAlias` و `keyPassword` قرار داد. برای آپدیت نصب‌های آزمایشی فعلی با همان امضا، فقط در محیط تست متغیر Gradle به نام `ORG_GRADLE_PROJECT_useStagingDebugSigner=true` را تنظیم کنید. بیلد انتشار عادی به کلید انتشار نیاز دارد. فایل کلید و رمزها را در Git قرار ندهید.
- کاربر دانلود را در اپ می‌بیند و نصب را در صفحهٔ خود اندروید تأیید می‌کند. اگر اندروید اجازه بخواهد، کاربر اجازهٔ نصب از این برنامه را فعال می‌کند، برمی‌گردد و «نصب» را می‌زند.
