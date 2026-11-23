<?php

namespace App\Exceptions;

use App\Services\Panel\PanelException;
use App\Services\Telegram\TelegramMessage;
use App\Services\Telegram\TelegramNotifier;
use App\Support\ApiError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * تنها جایی که تصمیم می‌گیرد یک استثنای API چطور لاگ شود، چه چیزی به ادمین خبر
 * بدهد و کاربر چه ببیند.
 *
 * چرا؟ قبلاً هر ۴۰۱ عادی (ساعت کج، nonce تکراری) با سطح ERROR و ۵۵ خط استک در
 * laravel.log می‌نشست؛ با روشن شدن تلگرام همان نویز چت ادمین را می‌بست و خطای
 * واقعی گم می‌شد.
 */
class ApiExceptionReporter
{
    /** کدهایی که تکرارِ ناگهانی‌شان نشانه‌ی حمله یا نسخه‌ی خراب است. */
    private const BURST_CODES = ['bad_signature', 'bad_device_key', 'attestation_failed', 'replay', 'bad_request', 'bad_ephemeral_key'];

    public function __construct(private readonly TelegramNotifier $telegram)
    {
    }

    /**
     * تنها تصمیم‌گیرِ گزارش برای درخواست‌های api/*. بیرون از API (پنل ادمین، کنسول)
     * null تا رفتار عادیِ لاراول بماند.
     *
     * خطای سمت ما با سطحِ کاتالوگ و کلیدِ «api.<code>» لاگ می‌شود (نه متنِ فنی)، تا
     * هم فیلترِ سطحِ پنل درست کار کند هم عنوانِ هشدار خوانا باشد؛ استک در context.
     */
    public function reportThrowable(Throwable $e): ?bool
    {
        if (! rescue(fn () => request()->is('api/*'), false, false) && ! $e instanceof ApiException) {
            return null;
        }

        $api = self::map($e);
        if ($api->isClientFault()) {
            return $this->report($api);
        }

        $level = $e instanceof FatalError ? 'critical' : ApiError::level($api->errorCode);
        Log::log($level, 'api.' . $api->errorCode, array_filter([
            'exception' => $e,
            'error'     => $e->getMessage(),
            'status'    => $api->status(),
            'device'    => rescue(fn () => Context::get('device'), null, false),
        ] + $api->context, fn ($v) => $v !== null && $v !== ''));

        return false;
    }

    /**
     * گزارشِ خطای «تقصیر کلاینت»: یک خط، بدون استک. false یعنی لاگ پیش‌فرض لاراول
     * اجرا نشود. خطاهای سمت ما null برمی‌گردانند تا مسیر عادی (فایل + تلگرام) برود.
     */
    public function report(ApiException $e): ?bool
    {
        if (! $e->isClientFault()) {
            return null;
        }

        rescue(function () use ($e) {
            Log::channel(self::fileChannel())->log(ApiError::level($e->errorCode), 'api.' . $e->errorCode, array_filter([
                'detail' => $e->getMessage(),
                'status' => $e->status(),
                'route'  => Context::get('route'),
                'device' => Context::get('device'),
                'ref'    => Context::get('ref'),
            ] + $e->context, fn ($v) => $v !== null && $v !== ''));

            $this->detectBurst($e);
        }, report: false);

        return false;
    }

    /** هر Throwable روی api/* → پاسخ یکدستِ {error, message, message_fa, ref}. */
    public function render(Throwable $e, Request $request): JsonResponse
    {
        $api = self::map($e);
        $extra = [];

        if ($e instanceof ValidationException) {
            // فقط نامِ فیلدها؛ مقدارها ممکن است توکن یا کلید باشند
            $extra['fields'] = array_keys($e->errors());
        }

        $headers = ['Cache-Control' => 'no-store'];
        if ($api->retryAfter !== null && $api->retryAfter > 0) {
            $headers['Retry-After'] = (string) $api->retryAfter;
        }

        return response()->json(
            ApiError::payload($api->errorCode, rescue(fn () => Context::get('ref'), null, false), $extra),
            $api->status(),
            $headers,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    public static function map(Throwable $e): ApiException
    {
        return match (true) {
            $e instanceof ApiException                  => $e,
            $e instanceof ValidationException           => new ApiException('validation_failed', previous: $e),
            $e instanceof TooManyRequestsHttpException  => new ApiException(
                'rate_limited',
                retryAfter: (int) ($e->getHeaders()['Retry-After'] ?? 60),
                previous: $e,
            ),
            $e instanceof NotFoundHttpException         => new ApiException('not_found', previous: $e),
            $e instanceof MethodNotAllowedHttpException => new ApiException('method_not_allowed', previous: $e),
            $e instanceof PostTooLargeException         => new ApiException('payload_too_large', previous: $e),
            $e instanceof AuthenticationException       => new ApiException('needs_reattest', previous: $e),
            $e instanceof PanelException                => new ApiException(
                $e->isTransient() ? 'panel_unavailable' : 'panel_rejected',
                previous: $e,
            ),
            $e instanceof DecryptException              => new ApiException('key_corrupt', previous: $e),
            // هرگز getMessage(): شامل SQL و bindingهاست
            $e instanceof QueryException, $e instanceof PDOException => new ApiException('storage_failure', previous: $e),
            $e instanceof HttpExceptionInterface        => new ApiException(match (true) {
                $e->getStatusCode() === 503 => 'maintenance',
                $e->getStatusCode() < 500   => 'bad_request',
                default                     => ApiError::SERVER,
            }, previous: $e),
            default => new ApiException(ApiError::SERVER, previous: $e),
        };
    }

    /**
     * یک کلاینت خراب ساکت می‌ماند، ولی اگر یک کد امنیتی در یک دقیقه از آستانه رد
     * شد (مثلاً نسخه‌ی کرک‌شده یا حمله) یک هشدار بحرانی می‌رود — فقط دقیقاً روی
     * آستانه، پس حداکثر یک پیام در دقیقه برای هر کد.
     */
    private function detectBurst(ApiException $e): void
    {
        if (! in_array($e->errorCode, self::BURST_CODES, true)) {
            return;
        }

        $key = 'api:burst:' . $e->errorCode . ':' . now()->format('YmdHi');
        Cache::add($key, 0, 120);
        $count = (int) Cache::increment($key);
        $threshold = (int) config('telegram.security_burst', 30);

        if ($count !== $threshold) {
            return;
        }

        $this->telegram->notify(new TelegramMessage(
            event: 'هجوم خطای امنیتی',
            level: 'critical',
            reason: "{$threshold} بار «{$e->errorCode}» در یک دقیقه — نسخه‌ی دستکاری‌شده یا حمله؟",
            code: $e->errorCode,
            endpoint: (string) Context::get('route'),
            ref: (string) Context::get('ref'),
            category: 'security',
        ));
    }

    /** اولین کانال فایلیِ stack (نه تلگرام) — تا خطای کلاینت هرگز به بات نرسد. */
    private static function fileChannel(): string
    {
        foreach ((array) config('logging.channels.stack.channels', []) as $ch) {
            if ($ch !== 'telegram') {
                return (string) $ch;
            }
        }

        return 'single';
    }
}
