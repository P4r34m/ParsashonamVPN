<?php

namespace Tests\Unit;

use App\Services\Security\Attestation\GooglePlayIntegrityVerifier;
use PHPUnit\Framework\TestCase;

class PlayIntegrityTest extends TestCase
{
    private int $now = 1_760_000_000_000; // ms ثابت برای تعیّن‌گرایی

    private function verifier(array $expectedCerts = ['CERT_A']): GooglePlayIntegrityVerifier
    {
        return new GooglePlayIntegrityVerifier('com.freevpn.freevpn', null, $expectedCerts);
    }

    private function validPayload(string $challenge): array
    {
        return [
            'requestDetails' => [
                'requestPackageName' => 'com.freevpn.freevpn',
                'requestHash'        => $challenge,
                'timestampMillis'    => $this->now,
            ],
            'appIntegrity' => [
                'appRecognitionVerdict'    => 'PLAY_RECOGNIZED',
                'certificateSha256Digest'  => ['CERT_A'],
            ],
            'deviceIntegrity' => [
                'deviceRecognitionVerdict' => ['MEETS_DEVICE_INTEGRITY', 'MEETS_STRONG_INTEGRITY'],
            ],
        ];
    }

    public function test_valid_payload_passes(): void
    {
        $r = $this->verifier()->evaluatePayload($this->validPayload('chal-1'), 'chal-1', $this->now);
        $this->assertTrue($r->passed);
        $this->assertSame('MEETS_STRONG_INTEGRITY', $r->level);
        $this->assertNotNull($r->fingerprint);
    }

    public function test_challenge_mismatch_fails(): void
    {
        $r = $this->verifier()->evaluatePayload($this->validPayload('chal-1'), 'other', $this->now);
        $this->assertFalse($r->passed);
    }

    public function test_package_mismatch_fails(): void
    {
        $p = $this->validPayload('c');
        $p['requestDetails']['requestPackageName'] = 'com.evil.app';
        $this->assertFalse($this->verifier()->evaluatePayload($p, 'c', $this->now)->passed);
    }

    public function test_stale_timestamp_fails(): void
    {
        $p = $this->validPayload('c');
        $p['requestDetails']['timestampMillis'] = $this->now - 10 * 60 * 1000;
        $this->assertFalse($this->verifier()->evaluatePayload($p, 'c', $this->now)->passed);
    }

    public function test_app_not_recognized_fails(): void
    {
        $p = $this->validPayload('c');
        $p['appIntegrity']['appRecognitionVerdict'] = 'UNRECOGNIZED_VERSION';
        $this->assertFalse($this->verifier()->evaluatePayload($p, 'c', $this->now)->passed);
    }

    public function test_certificate_mismatch_fails(): void
    {
        $p = $this->validPayload('c');
        $p['appIntegrity']['certificateSha256Digest'] = ['SOME_OTHER_CERT'];
        $this->assertFalse($this->verifier()->evaluatePayload($p, 'c', $this->now)->passed);
    }

    public function test_weak_device_fails(): void
    {
        $p = $this->validPayload('c');
        $p['deviceIntegrity']['deviceRecognitionVerdict'] = ['MEETS_BASIC_INTEGRITY'];
        $this->assertFalse($this->verifier()->evaluatePayload($p, 'c', $this->now)->passed);
    }

    public function test_no_expected_cert_skips_cert_check(): void
    {
        $p = $this->validPayload('c');
        $p['appIntegrity']['certificateSha256Digest'] = ['anything'];
        $r = $this->verifier([])->evaluatePayload($p, 'c', $this->now); // expected empty → skip
        $this->assertTrue($r->passed);
    }
}
