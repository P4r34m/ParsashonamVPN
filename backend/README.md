## اتصال FreeV2RayBot به مدیریت اپ

در چت خصوصی ربات، در «پنل مدیریت اپ رایگان» آدرس پایه HTTPS همین بک‌اند، ایمیل و رمز حساب ادمین Filament را وارد کنید. برای مثال، آدرس پایه `https://app.example.com` است. ربات مسیر `/api/admin/v1` را به آن اضافه می‌کند. حساب باید به پنل `/admin` دسترسی داشته باشد. وب‌سرور باید هدر Authorization را به PHP-FPM برساند. پشت reverse proxy، HTTPS باید از پراکسی مورداعتماد به Laravel منتقل شود.

`GET /api/admin/v1/schema` با HTTP Basic روی HTTPS، فهرست فیلدها و عملیات «سرورها» و «تنظیمات» را می‌دهد. API تغییرات را از بدنهٔ JSON می‌خواند. تنظیمات جزئی با PATCH ذخیره می‌شوند. مقدارهای ذخیره‌شدهٔ توکن تلگرام، کلید پاسارگارد و URI اتصال سرور در پاسخ‌های API نمایش داده نمی‌شوند.

پس از به‌روزرسانی بک‌اند، `php artisan migrate --force` را اجرا کنید. وقتی FreeV2RayBot برای نخستین بار گروه گزارش و تاپیک برنامه را ثبت می‌کند، ارسال هشدار فعال می‌شود. بعد از آن ادمین می‌تواند آن را در تنظیمات اپ خاموش کند. ربات اعلان‌ها را از صف همین برنامه دریافت می‌کند و پس از ارسال به تلگرام رسید می‌دهد. دکمهٔ آزمایش، پیام را در همان صف می‌گذارد. در زمان قطعی، تا ۱۰۰۰ پیام آخر نگه داشته می‌شود. اگر ارسال انجام شود و رسید به بک‌اند نرسد، تحویل مجدد ممکن است.

## گفت‌وگوی پشتیبانی

بخش «گزارش مشکل» پیام‌های هر نصب را با نام ثابتی مثل «یار ۱۲» در یک گفت‌وگو نگه می‌دارد. مسیرهای `POST /api/v1/support/history` و `POST /api/v1/support/send` امضای کلید همان نصب را بررسی می‌کنند. با به‌روزرسانی روی نسخهٔ قبلی تاریخچه حفظ می‌شود. نصب با کلید جدید گفت‌وگوی تازه می‌گیرد. متن پیام‌ها در دیتابیس با کلید برنامه رمز می‌شود.

برای فعال شدن این بخش، migrationهای بک‌اند را اجرا و ربات را به نسخهٔ دارای پشتیبانی اپ به‌روزرسانی کنید. ربات پیام‌های تحویل‌نشده را از `/api/admin/v1/support/pending` می‌گیرد و پس از ارسال به تلگرام رسید می‌دهد. پاسخ ادمین از ربات یا پنل وب به همان تاریخچه اضافه می‌شود.

ادمین می‌تواند از همان گفت‌وگو در پنل یا ربات، بررسی لاگ‌های ۲۴ ساعت اخیر برنامه را درخواست و سطح اطلاعات، هشدار یا خطا را انتخاب کند. کاربر در نسخهٔ سازگار، متن گزارش را پیش از ارسال می‌بیند و می‌تواند درخواست را رد کند. با تأیید او، همان گزارش در تاریخچهٔ گفت‌وگو ثبت و به تاپیک پشتیبانی فرستاده می‌شود. گزارش با حداکثر ۲۸۰۰ واحد UTF-16، جدیدترین سطرهای کامل را در خود جا می‌دهد.

## آمار استفاده از اپ

ادمین می‌تواند خلاصهٔ آمار را از `GET /api/admin/v1/analytics/summary?days=7` و فهرست صفحه‌بندی‌شدهٔ نصب‌ها را از `GET /api/admin/v1/analytics/installations?days=7&page=1` بگیرد. بازهٔ ۱ تا ۳۰ روز، امروز را هم به وقت تهران در بر می‌گیرد. ساعت اوج از مجموع ثانیه‌های حضور اپ روی صفحه محاسبه می‌شود. تعداد نصب‌ها بر اساس هویت ثبت‌شدهٔ همین برنامه است. نسخهٔ هر نصب از آخرین گزارش برنامه یا ثبت‌نام آن می‌آید.

نسخهٔ مجهز به آمار، تعداد بازشدن و زمان حضور روی صفحه را در بازه‌های نیم‌ساعته با امضای نصب به `POST /api/v1/usage` می‌فرستد. گزارش‌های حداکثر هفت روز اخیر پذیرفته می‌شوند. با اجرای زمان‌بند لاراول، هر شب داده‌های نیم‌ساعتهٔ پیش از بازهٔ ۳۰ روزه پاک می‌شوند. نصب‌های قدیمی هم در شمار نصب‌ها می‌آیند و تا اولین گزارش، مصرفشان در فهرست «نامشخص» است. مجموع بازشدن و زمان فقط فعالیت گزارش‌شده را نشان می‌دهد.

## انتشار به‌روزرسانی اندروید از ربات

روی سرور اوبونتو، بعد از به‌روزرسانی مخزن و اجرای migrationها، زمان‌بند انتشار را یک بار فعال کنید. واحد زیر برای مسیر نصب `/var/www/freevpn` و دسترسی گیت کاربر استقرار روی همین سرور تنظیم شده است.

```bash
cd /var/www/freevpn/backend
install -m 0644 deploy/freevpn-apk-publisher.{service,timer} /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now freevpn-apk-publisher.timer
```

در چت خصوصی ربات، «پنل مدیریت اپ رایگان» و سپس «انتشار آخرین نسخه» را بزنید. سرور آخرین تگ انتشار به شکل `staging-apk-VERSION-BUILD` را بر اساس شمارهٔ نسخه و بیلد انتخاب می‌کند. تگ باید فایل `ParsashonamVPN-VERSION.apk` و هش SHA256 آن را در عنوان تگ داشته باشد. بعد از تطبیق هش دانلود عمومی، نسخه در تنظیمات اپ اعلام می‌شود. «وضعیت انتشار» نتیجه را نشان می‌دهد. تنظیم اجباری بودن آپدیت از پنل مدیریت خوانده می‌شود.

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

### ویدیوهای بخش آموزش‌ها

در پنل وب، «آموزش‌ها ← افزودن آموزش» عنوان، لینک مستقیم HTTPS ویدیو یا فایل MP4، ترتیب و وضعیت انتشار را ثبت می‌کند. فایل بارگذاری‌شده در دیسک خصوصی Laravel ذخیره می‌شود. در «دسته‌های آموزش» می‌توانید دسته بسازید، نام و ترتیبش را تغییر دهید و آن را به شاخهٔ دیگری ببرید. برای حذف دسته، ابتدا آموزش‌ها و زیردسته‌هایش را منتقل یا حذف کنید. آموزش‌های قبلی و آموزش‌هایی که برایشان دسته انتخاب نشده در سطح اصلی نمایش داده می‌شوند. اپ و ربات از `GET /api/v1/tutorials/browse` فهرست یکسانی می‌گیرند. برای باز کردن هر دسته شناسهٔ آن را در `category_id` بفرستید. نسخه‌های قبلی همچنان کل آموزش‌های منتشرشده را از `/api/v1/tutorials` دریافت می‌کنند. پخش و جابه‌جایی در ویدیو از HTTP Range استفاده می‌کند.

سقف فایل ورودی ۲۰ MiB است. لینک ویدیو به آپلود روی سرور نیاز ندارد. برای بارگذاری فایل‌های تا این سقف روی Ubuntu، در vhost مربوط به `app.starter-m.cloud` در Nginx، داخل بلوک `server` مربوط به HTTPS مقدار زیر را تنظیم کنید:

```nginx
client_max_body_size 22m;
```

داخل همان `location = /index.php` که درخواست را به PHP-FPM می‌فرستد، مقادیر زیر را به `PHP_VALUE` اضافه کنید (در صورت وجود مقادیر قبلی را حفظ کنید):

```nginx
fastcgi_param PHP_VALUE "upload_max_filesize=20M\npost_max_size=22M";
```

سپس `nginx -t && systemctl reload nginx` را اجرا کنید. خطای 413 از Nginx نشانهٔ محدودیت حجم درخواست است. دسترسی نوشتن PHP-FPM به `storage/app/private` برای فایل‌ها لازم است.
