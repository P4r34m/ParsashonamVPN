<?php

namespace App\Services\Security\Attestation;

/** نتیجه‌ی بررسی صحت دستگاه/اپ. */
class IntegrityResult
{
    public function __construct(
        public bool $passed,
        public string $level = 'UNKNOWN',       // MEETS_STRONG_INTEGRITY | DEV_BYPASS | ...
        public ?string $fingerprint = null,     // برای خوشه‌بندی keybox
        public ?string $reason = null,
    ) {
    }

    public static function pass(string $level, ?string $fingerprint = null): self
    {
        return new self(true, $level, $fingerprint);
    }

    public static function fail(string $reason): self
    {
        return new self(false, 'FAILED', null, $reason);
    }
}
