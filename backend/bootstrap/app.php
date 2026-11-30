<?php

use App\Exceptions\ApiExceptionReporter;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticatePanelAdmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Psr\Log\LogLevel;
use Symfony\Component\ErrorHandler\Error\FatalError;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [AssignRequestId::class]);
        $middleware->prependToPriorityList(SubstituteBindings::class, AuthenticatePanelAdmin::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // خطای «تقصیر کلاینت» (امضای بد، nonce تکراری، ساعت کج…) مسیر منفیِ عادیِ
        // این API است نه باگ: یک خط لاگ بدون استک و بدون هشدار. خطای سمت ما با
        // سطحِ کاتالوگ (مثلاً critical برای بی‌سرور/بی‌کلید) و استک به فایل و تلگرام.
        // سطحِ پیش‌فرضِ لاراول برای همه «error» بود، پس تنظیمِ «فقط بحرانی» در پنل
        // قطعیِ کامل را هرگز نشان نمی‌داد.
        $exceptions->report(fn (Throwable $e) => app(ApiExceptionReporter::class)->reportThrowable($e));

        // تایم‌اوت/کمبود حافظه: پروسه به terminate نمی‌رسد، پس هشدار باید درجا برود
        // (critical = ارسالِ مسدودکننده). با «error» پیش‌فرض در defer گیر می‌کرد و گم می‌شد.
        $exceptions->level(FatalError::class, LogLevel::CRITICAL);

        // تنها جایی که پاسخ خطای API ساخته می‌شود؛ هیچ استثنایی از کنارش رد نمی‌شود
        // و حتی با APP_DEBUG=true استک/مسیر فایل/SQL به اپ نمی‌رسد.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null; // پنل ادمین رفتار عادی لاراول را نگه می‌دارد
            }

            return app(ApiExceptionReporter::class)->render($e, $request);
        });
    })->create();
