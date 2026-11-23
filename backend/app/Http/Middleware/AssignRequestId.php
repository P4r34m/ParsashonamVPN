<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * به هر درخواست API یک ref کوتاه می‌دهد که هم در پاسخ خطا هست، هم در هر خط لاگ
 * (Context خودکار به لاگ می‌چسبد)، هم در هشدار تلگرام. کاربر ref را برای
 * پشتیبانی می‌فرستد و ادمین همان درخواست را فوراً پیدا می‌کند.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $ref = bin2hex(random_bytes(6));

        Context::add('ref', $ref);
        Context::add('route', $request->method() . ' /' . ltrim($request->path(), '/'));

        // فقط پیشوند شناسه‌ی دستگاه، تا لاگ به PII تبدیل نشود
        $deviceId = $request->isJson() ? $request->json('device_id') : null;
        if (is_string($deviceId) && $deviceId !== '') {
            Context::add('device', substr($deviceId, 0, 8));
        }

        $response = $next($request);
        $response->headers->set('X-Request-Id', $ref);

        return $response;
    }
}
