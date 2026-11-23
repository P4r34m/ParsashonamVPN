<?php

namespace App\Exceptions;

use App\Support\ApiError;
use RuntimeException;
use Throwable;

/**
 * خطای API با کدی از کاتالوگ ApiError.
 *
 * پیامِ استثنا («detail») متن فنی و فقط برای لاگ است؛ کاربر همیشه متن کاتالوگ را
 * می‌بیند. context هم فقط به لاگ می‌رود، پس نباید داده‌ی حساس خام داشته باشد.
 */
class ApiException extends RuntimeException
{
    /** @param  array<string, scalar|null>  $context */
    public function __construct(
        public readonly string $errorCode,
        string $detail = '',
        public readonly array $context = [],
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
        private readonly ?int $statusOverride = null,
    ) {
        parent::__construct($detail !== '' ? $detail : $errorCode, 0, $previous);
    }

    public function status(): int
    {
        return $this->statusOverride ?? ApiError::status($this->errorCode);
    }

    public function isClientFault(): bool
    {
        return ApiError::isClientFault($this->errorCode);
    }
}
