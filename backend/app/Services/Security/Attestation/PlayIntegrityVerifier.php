<?php

namespace App\Services\Security\Attestation;

interface PlayIntegrityVerifier
{
    /**
     * توکن Play Integrity را با challenge بررسی می‌کند.
     *
     * @param  string $token      توکن رمزگذاری‌شده‌ی Play Integrity از کلاینت
     * @param  string $challenge  چالش یک‌بارمصرفی که سرور صادر کرده بود
     */
    public function verify(string $token, string $challenge): IntegrityResult;
}
