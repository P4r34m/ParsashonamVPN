# FreeVPN

اپ موبایل VPN رایگان (اندروید-اول، Flutter) با کانفیگ‌های v2ray، تحویل **امن و
رمزنگاری‌شده‌ی** کانفیگ از سرور، اتصال «سریع‌ترین/کمترین پینگ» یا انتخاب دستی، و
پنل مدیریت وب. مانیتایز با AdMob.

```
FreeVPN/
├─ backend/     Laravel 13 + Filament — API امن + پنل مدیریت
├─ app/         Flutter — کلاینت (فعلاً لایه‌ی امنیت + رمزگشایی)
└─ docs/        SECURITY.md (راهنمای پیاده‌سازی) + SECURITY-DESIGN.md (طراحی کامل)
```

## وضعیت فعلی

| بخش | وضعیت |
|---|---|
| بک‌اند Laravel + Filament | ✅ ساخته شد |
| مدل داده (servers, app_settings, devices, server_keys) | ✅ |
| **API امن کانفیگ (پاکت double-DH + attestation + anti-replay)** | ✅ ساخته و **تست‌شده** |
| اندپوینت تنظیمات ریموت + صفحه‌ی پنل | ✅ |
| کلاینت رمزگشایی Dart | ✅ + `flutter analyze` پاک |
| اپ Flutter: اتصال v2ray + پینگ (سریع‌ترین/دستی) + UI RTL + AdMob | ✅ سورس کامل، `analyze` پاک |
| پلاگین StrongBox (Kotlin) + AndroidManifest | ✅ |
| **ساخت APK دیباگ** | ✅ ساخته شد — `FreeVPN-debug.apk` (شامل هسته‌ی v2ray + libsodium) |
| تست‌ها | ✅ PHP ۲۰/۲۰ + Dart ۱۴/۱۴ + e2e ۱۱/۱۱ |
| Play Integrity واقعی (سرور) | ✅ evaluatePayload + ۸ تست؛ decode از طریق REST/OAuth |
| TLS pinning واقعی روی سرور production | ⬜ فاز نهایی (قبل از انتشار) |

امنیت تحویل کانفیگ — خواسته‌ی اصلی — کامل و **اثبات‌شده** است. جزئیات: [docs/SECURITY.md](docs/SECURITY.md).

### رسپی بیلد روی این ماشین (نکات مهم)
- googleapis بلاک است → از **میرر** برای artifactهای Flutter/pub: `FLUTTER_STORAGE_BASE_URL=https://storage.flutter-io.cn`، `PUB_HOSTED_URL=https://pub.flutter-io.cn`.
- Gradle متغیر محیطی پراکسی را نمی‌خواند → پراکسی `127.0.0.1:10808` در `android/gradle.properties` تنظیم شده (dl.google.com فقط از این مسیر در دسترس است).
- استک پایدار: **AGP 8.9.1 + Gradle 8.11.1 + Kotlin 2.1.20 + compileSdk 36 + JDK 17** (`C:\Users\AS\jdk17\...` در `org.gradle.java.home`). استک بلیدینگ‌اجِ تمپلیت (AGP 9) با پلاگین‌ها ناسازگار بود.
- **دیسک C: پر است** → بیلد روی `F:\freevpn-app` با `GRADLE_USER_HOME`/`PUB_CACHE`/`TMP` روی F: انجام شد. APK خروجی در ریشه‌ی پروژه: `FreeVPN-debug.apk`.
- ساخت APK نهایی سبک‌تر: `flutter build apk --release --split-per-abi` (به‌جای دیباگ ۲۵۹مگ).

## راه‌اندازی بک‌اند

```bash
cd backend
composer install
cp .env.example .env && php artisan key:generate     # (اگر تازه clone کردی)
php artisan migrate
php artisan vpn:keygen          # کلید استاتیک X25519 سرور
php artisan vpn:manifest --write   # manifest کلید عمومی برای امبد در اپ
php artisan serve
```

پنل مدیریت: `http://127.0.0.1:8000/admin` — کاربر پیش‌فرض توسعه: `admin@freevpn.local` / `password`.

### تست امنیت

```bash
php artisan vpn:selftest                         # ۹/۹ تست رمزنگاری (مثبت+منفی)
php tests/manual/client_harness.php http://127.0.0.1:8000   # ۱۱/۱۱ تست end-to-end
```

## اپ (Flutter)

Flutter هنوز روی این ماشین نصب نیست. پس از نصب:

```bash
cd app
flutter create .          # پر کردن پوشه‌های android/ios (lib/ حفظ می‌شود)
flutter pub get
```

سپس `assets/manifest.json` را با خروجی `vpn:manifest` هماهنگ نگه‌دار. راهنمای کامل: [app/README.md](app/README.md).

## نقشه راه

- **فاز ۱–۲:** TLS + SPKI pinning، کلاینت واقعی Flutter (رمزگشایی روی دستگاه).
- **فاز ۳:** attestation واقعی (Play Integrity + StrongBox) — قبل از انتشار عمومی الزامی.
- **فاز ۴:** UI، `flutter_v2ray` (اتصال + delay test سمت کلاینت)، AdMob، محدودسازی آسیب.

منبع کانفیگ می‌تواند بعداً از پنل‌های واقعی (3x-ui/PasarGuard/Remnawave) با الگوی
`PanelDriver` که در پروژه‌ی `FreeV2ray` داری بیاید — به‌جای پیست دستی.
