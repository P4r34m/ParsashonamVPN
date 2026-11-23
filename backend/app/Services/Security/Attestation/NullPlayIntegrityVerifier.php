<?php

namespace App\Services\Security\Attestation;

/**
 * درایور توسعه: هر توکنی را می‌پذیرد. فقط برای local/dev.
 * هشدار: هرگز در production استفاده نشود — attestation واقعی را دور می‌زند.
 */
class NullPlayIntegrityVerifier implements PlayIntegrityVerifier
{
    public function verify(string $token, string $challenge): IntegrityResult
    {
        return IntegrityResult::pass('DEV_BYPASS', fingerprint: 'dev-'.substr(hash('sha256', $token), 0, 16));
    }
}
