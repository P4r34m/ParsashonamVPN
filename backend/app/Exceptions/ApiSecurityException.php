<?php

namespace App\Exceptions;

/**
 * خطای امنیتی API (امضا، nonce، ساعت، ثبت‌نام). همان ApiException با امضای سازنده‌ی
 * قدیمی تا همه‌ی throwهای موجود دست‌نخورده بمانند.
 */
class ApiSecurityException extends ApiException
{
    public function __construct(string $errorCode, string $message, public int $status = 403, ?int $retryAfter = null)
    {
        parent::__construct($errorCode, $message, retryAfter: $retryAfter, statusOverride: $status);
    }
}
