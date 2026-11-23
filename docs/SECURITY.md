# امنیت API کانفیگ — راهنمای پیاده‌سازی (NOX-DEFENSE)

هدف: کانفیگ‌های v2ray طوری تحویل داده شوند که **قابل دیکد شدن نباشند**. این سند طراحی
(`SECURITY-DESIGN.md`) را به کدِ واقعی این پروژه وصل می‌کند و نشان می‌دهد چه چیزی
همین‌الان ساخته و **تست** شده و چه چیزی برای production باقی مانده.

> صداقت مهندسی: «غیرقابل‌دیکد مطلق» ممکن نیست. هر کلاینتی که کانفیگ را استفاده می‌کند،
> ابزار خواندنش را هم دارد؛ یک مهندس معکوس روی دستگاه روت‌شده در نهایت به آن می‌رسد.
> کاری که این طرح می‌کند: **شکست کامل** مهاجم شبکه/اسنیفر/اسکرپر، و **محدود و قابل‌ردیابی
> کردنِ** تنها حمله‌ی باقی‌مانده (روت + Frida).

---

## لایه‌ها و نگاشت به کد

| لایه | چه می‌کند | کد سرور | کد اپ |
|---|---|---|---|
| **L2 پاکت double-DH** | محرمانگی مستقل از TLS | `app/Services/Security/ConfigEnvelope.php` | `app/lib/security/config_envelope.dart` |
| **L4 ضد replay/امضا** | زمان، nonce یک‌بارمصرف، امضای ECDSA | `app/Services/Security/RequestSecurity.php` | امضا در `secure_config_client.dart` + `device_signer.dart` |
| **L3 attestation** | فقط اپ اصیل روی دستگاه اصیل | `EnrollController` + `Attestation/*` | `integrity_provider.dart` (+ StrongBox) |
| **L5 محدودسازی آسیب** | زیرمجموعه per-device، چرخش | `ConfigCatalog.php` + `config_rotation_id` | — |
| **L1 transport** | TLS 1.3 + SPKI pinning | nginx (production) | `cert_pinning.dart` |

## قلب کار: پاکت double-DH (L2)

```
dh_ee = X25519(server_ephemeral, client_ephemeral)   → forward secrecy
dh_es = X25519(server_static,    client_ephemeral)   → احراز هویت سرور
k     = BLAKE2b-256("noxvpn/v1/kdf" ‖ dh_ee ‖ dh_es ‖ ec ‖ es_pub ‖ S_pub ‖ key_id)
ct    = XChaCha20-Poly1305-IETF(payload, aad, nonce, k)
```

**چرا مهاجم نمی‌تواند دیکد کند؟** برای ساختن `k` به `dh_es` نیاز است، و برای `dh_es`
به کلید خصوصی استاتیک سرور (`S_priv`). داخل APK **فقط `S_pub` (عمومی)** قرار می‌گیرد؛
هیچ راز قابل‌رمزگشایی در باینری نیست. مهاجمِ شبکه — حتی با TLS کاملاً باز — فقط چند
نقطه‌ی عمومی X25519 و یک ciphertext می‌بیند. کلید کلاینت هر بار **موقتی** است، پس
استخراج یک دستگاه فقط همان یک نشست را لو می‌دهد، نه همه را برای همیشه.

قالب envelope (بایتی): `[0]=ver | [1..4]=key_id(BE) | [5..36]=es_pub | [37..60]=nonce(24) | [61..]=ct‖tag`

## پروتکل دو اندپوینت

- `GET  /api/v1/enroll/challenge` — چالش یک‌بارمصرف.
- `POST /api/v1/enroll` — یک‌بار در هر نصب؛ Play Integrity + ثبت کلید عمومی امضای دستگاه.
- `POST /api/v1/configs` — هر اجرا؛ مسیر داغ، پاسخِ پاکت double-DH.

بدنه‌ی `configs`: `{ v, key_id, device_id, ec(b64 32B), ts(ms), nonce(b64 16B) }`
هدر: `X-Sig: base64(ECDSA-P256-SHA256("POST\n/api/v1/configs\n{ts}\n{nonce}\n{sha256hex(body)}"))`

سرور fail-closed در هر گام: زمان → امضا → replay → rate limit → seal.

## پوشش تهدید (صادقانه)

| مهاجم | نتیجه | چرا |
|---|---|---|
| اسنیفر منفعل | **کاملاً شکست** | TLS + پاکت رمزنگاری‌شده؛ روی سیم فقط نقاط عمومی و ciphertext. |
| MITM فعال + CA کاربر | **کاملاً شکست** | pinning؛ و حتی با حذف pinning، `dh_es` سرور را احراز می‌کند. |
| اسکرپر / APK بازبسته‌بندی | **شکست در مقیاس** | بدون Play Integrity + کلید سخت‌افزاری، enrollment ممکن نیست ⇒ هر `/configs` با `403`. |
| روت + Frida | **فقط محدود می‌شود** | اپ باید برای استفاده رمزگشایی کند؛ hook روی RAM پلین‌تکست را می‌خواند. با زیرمجموعه + واترمارک + چرخش، آسیب کوچک و قابل‌ردیابی می‌ماند. |

## چه چیزی همین‌الان ساخته و تست شده ✅

فاز ۰ (کاملاً Laravel، بدون نیاز به Flutter):
- پاکت double-DH، enrollment، امضا/replay/rate-limit، زیرمجموعه، چرخش کلید.
- `php artisan vpn:selftest` → **۹/۹** تست رمزنگاری (مثبت + منفی: دستکاری، کلید اشتباه، نقطه‌ی مرتبه‌کوچک).
- `php tests/manual/client_harness.php` روی سرور زنده → **۱۱/۱۱** تست end-to-end با یک
  کلاینت **مستقل** (اثبات interop: enroll → fetch → decrypt، و رد replay/امضا/زمان).

## باقی‌مانده برای production (به‌ترتیب اولویت)

1. **فاز ۱ TLS + SPKI pinning** — nginx TLS 1.3، محاسبه‌ی pin، فعال‌سازی `cert_pinning.dart`.
2. **فاز ۲ کلاینت واقعی Flutter** — نصب Flutter، `sodium_libs` (Sumo)، تست رمزگشایی روی دستگاه. (پس از این، #1 و #2 کاملاً بسته‌اند.)
3. **فاز ۳ attestation** — `VPN_ATTESTATION_DRIVER=google`، پیاده‌سازی `GooglePlayIntegrityVerifier`
   (چک‌ها در کامنت کلاس)، کانال Kotlin StrongBox، `require_signature=true`. **قبل از انتشار عمومی الزامی است** (این چیزی است که اسکرپر را می‌بندد).
4. **فاز ۴ محدودسازی آسیب** — `VPN_SUBSET_SIZE>0`، واترمارک per-config (نیازمند تولید کانفیگ per-device از پنل)، کانری، obfuscation (`flutter build --obfuscate`), خوشه‌بندی keybox.

## چرخش کلید و کانفیگ

- **چرخش کانفیگ**: در پنل `is_active` را عوض کن و `config_rotation_id` را +۱ کن → کش کلاینت و زیرمجموعه‌ها باطل می‌شوند.
- **چرخش کلید استاتیک سرور**: `php artisan vpn:keygen` (کلید قبلی retired با ۷ روز هم‌پوشانی)، سپس `php artisan vpn:manifest --write` و انتشار manifest جدید در اپ. تا وقتی `S_pub` قبلی در APKهای قدیمی هست، آن‌ها کار می‌کنند.
- **رمز at-rest**: `x25519_secret` و `Server.config` هر دو با کست `encrypted` لاراول (APP_KEY) در دیتابیس رمز می‌شوند.

## نکته‌ی مهم درباره‌ی «احراز کلاینت» (نتیجه‌ی بازبینی خصمانه)

پاکت double-DH محرمانگی در برابر **اسنیفر/MITM** و **احراز هویت سرور** را تضمین می‌کند، اما
به‌تنهایی **کلاینت را احراز نمی‌کند**: یک مهاجم فعال که هندشیک مستندشده را با `ec` خودش اجرا کند،
پاسخِ رمزشده را با کلید خودش می‌گیرد و باز می‌کند. چیزی که مهاجم فعال/اسکرپر را می‌بندد، **امضای
هر درخواست (ECDSA) + attestation در enrollment** است.

- در **dev** این‌ها خاموش‌اند (`VPN_REQUIRE_SIGNATURE=false`, `VPN_ATTESTATION_DRIVER=null`) تا تست آسان باشد.
- در **production** یک **گارد fail-closed** در `AppServiceProvider::boot()` اضافه شده که اگر
  `APP_ENV=production` و (`attestation.driver=null` یا `require_signature=false`) باشد، **اپ بالا نمی‌آید**.
  پس یک استقرار ناامن به‌طور تصادفی باز نمی‌ماند.
- علاوه بر این: هر دستگاهِ ثبت‌شده در هر `/configs` از نظر TTL/ابطال بررسی می‌شود، همه‌ی روت‌های API
  `throttle` دارند (enroll سخت‌گیرانه‌تر)، و envelope دارای اعتبارسنجی نسخه است.

> این پروژه یک بازبینی خصمانه‌ی چندایجنتی (۵ بُعد × verify مستقل) را پشت سر گذاشت؛ ۲۲ یافته‌ی
> تأییدشده رفع شد. مهم‌ترین: باگ امضای نرم‌افزاری، fail-open در production، و گیر کردن حالت اتصال.

## متغیرهای محیطی مهم (`.env`)

```
VPN_ATTESTATION_DRIVER=null      # dev؛ در production: google
VPN_REQUIRE_SIGNATURE=false      # dev؛ در production: true
VPN_SUBSET_SIZE=0                # 0=همه؛ >0 آسیب را محدود می‌کند
VPN_CONFIG_TTL=600
VPN_ANDROID_PACKAGE=com.freevpn.app
# برای google:
VPN_GOOGLE_CREDENTIALS=/path/service-account.json
VPN_APK_CERT_SHA256=<digest1>,<digest2>
```
