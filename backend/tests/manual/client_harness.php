<?php

/**
 * هارنس کلاینت end-to-end — نقش اپ موبایل را بازی می‌کند و روی سرور زنده HTTP می‌زند.
 * رمزگشایی را مستقل از کلاس‌های سرور (با sodium خام) پیاده می‌کند تا interop اثبات شود.
 *
 * اجرا:
 *   php artisan serve  (در یک ترمینال)
 *   php tests/manual/client_harness.php [baseUrl] [manifestPath]
 */

$base = $argv[1] ?? 'http://127.0.0.1:8000';
$manifestPath = $argv[2] ?? __DIR__ . '/../../storage/app/private/manifest.json';
if (! is_file($manifestPath)) {
    $manifestPath = __DIR__ . '/../../storage/app/manifest.json';
}

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { echo "  \033[32mPASS\033[0m {$name}\n"; $pass++; }
    else { echo "  \033[31mFAIL\033[0m {$name}\n"; $fail++; }
}

function http(string $method, string $url, ?string $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($resp === false) { echo 'curl error: ' . curl_error($ch) . "\n"; }
    curl_close($ch);
    return [$code, $resp === false ? '' : $resp];
}

// --- manifest (کلید عمومی امبدشده در اپ) ---
$manifest = json_decode(file_get_contents($manifestPath), true);
$kdfContext = $manifest['kdf'];
$activeKey = null;
foreach ($manifest['keys'] as $k) { if ($k['status'] === 'active') { $activeKey = $k; break; } }
$activeKey ??= $manifest['keys'][0];
$keyId = (int) $activeKey['key_id'];
$sPub = base64_decode($activeKey['s_pub'], true);

echo "== FreeVPN client harness == base={$base} key_id={$keyId}\n";

// --- 1) enrollment ---
[$code, $body] = http('GET', "{$base}/api/v1/enroll/challenge");
check('GET challenge → 200', $code === 200);
$challenge = json_decode($body, true)['challenge'] ?? null;
check('challenge دریافت شد', ! empty($challenge));

// کلید امضای دستگاه: ECDSA P-256 (شبیه‌ساز StrongBox)
// روی ویندوز/Laragon مسیر openssl.cnf باید صریح داده شود (فقط برای تولید کلید در تست).
$sslConf = getenv('OPENSSL_CONF') ?: null;
foreach ([
    'C:/laragon/bin/php/php-8.3.23-Win32-vs16-x64/extras/ssl/openssl.cnf',
    PHP_BINARY ? dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf' : null,
] as $cand) {
    if ($cand && is_file($cand)) { $sslConf = $cand; break; }
}
$ecOpts = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
if ($sslConf) { $ecOpts['config'] = $sslConf; }
$ec = openssl_pkey_new($ecOpts);
if ($ec === false) { fwrite(STDERR, "openssl EC keygen failed (openssl.cnf?)\n"); exit(2); }
$details = openssl_pkey_get_details($ec);
$spkiDer = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $details['key']), true);
$signPubB64 = base64_encode($spkiDer);

$enrollBody = json_encode([
    'integrity_token' => 'dev-token',
    'challenge' => $challenge,
    'sign_pub' => $signPubB64,
    'platform' => 'android',
    'app_version' => '1.0.0',
]);
[$code, $body] = http('POST', "{$base}/api/v1/enroll", $enrollBody, ['Content-Type: application/json']);
check('POST enroll → 200', $code === 200);
$deviceId = json_decode($body, true)['device_id'] ?? null;
check('device_id دریافت شد', ! empty($deviceId));

// --- 2) config fetch (مسیر داغ) ---
$reqConfigs = function () use ($base, $keyId, $deviceId, $ec) {
    $ecSecret = random_bytes(32);
    $ecPublic = sodium_crypto_scalarmult_base($ecSecret);
    $ts = (int) round(microtime(true) * 1000);
    $nonce = base64_encode(random_bytes(16));
    $bodyArr = [
        'v' => 1, 'key_id' => $keyId, 'device_id' => $deviceId,
        'ec' => base64_encode($ecPublic), 'ts' => $ts, 'nonce' => $nonce,
    ];
    $raw = json_encode($bodyArr, JSON_UNESCAPED_SLASHES);
    $sts = "POST\n/api/v1/configs\n{$ts}\n{$nonce}\n" . hash('sha256', $raw);
    openssl_sign($sts, $sig, $ec, OPENSSL_ALGO_SHA256);
    [$code, $resp] = http('POST', "{$base}/api/v1/configs", $raw, [
        'Content-Type: application/json',
        'X-Sig: ' . base64_encode($sig),
    ]);
    return [$code, $resp, $ecSecret, $ecPublic, $raw, $nonce, $ts, $sig];
};

[$code, $resp, $ecSecret, $ecPublic] = $reqConfigs();
check('POST configs → 200', $code === 200);

// --- 3) رمزگشایی مستقل (اثبات interop) ---
$openEnvelope = function (string $env, string $ecSecret, string $ecPublic, string $sPub, string $kdfContext): ?string {
    if (strlen($env) < 61) return null;
    $ver = ord($env[0]);
    $keyId = unpack('N', substr($env, 1, 4))[1];
    $esPub = substr($env, 5, 32);
    $nonce = substr($env, 37, 24);
    $ct = substr($env, 61);
    $dhEe = sodium_crypto_scalarmult($ecSecret, $esPub);
    $dhEs = sodium_crypto_scalarmult($ecSecret, $sPub);
    $key = sodium_crypto_generichash(
        $kdfContext . $dhEe . $dhEs . $ecPublic . $esPub . $sPub . pack('N', $keyId), '', 32
    );
    $aad = chr($ver) . pack('N', $keyId) . $ecPublic . $esPub;
    $pt = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ct, $aad, $nonce, $key);
    return $pt === false ? null : $pt;
};

$plain = $openEnvelope($resp, $ecSecret, $ecPublic, $sPub, $kdfContext);
check('رمزگشایی مستقل envelope موفق بود', $plain !== null);
$payload = $plain ? json_decode($plain, true) : null;
check('پیلود شامل لیست configs است', is_array($payload['configs'] ?? null));
if ($payload) {
    echo '    → ' . count($payload['configs']) . " کانفیگ، rotation_id={$payload['rotation_id']}, ttl={$payload['ttl']}s\n";
}

// مهاجم شبکه که همین بایت‌ها را دارد ولی S_priv ندارد:
$wrongPub = sodium_crypto_scalarmult_base(random_bytes(32));
check('مهاجم با S_pub جعلی نمی‌تواند رمزگشایی کند',
    $openEnvelope($resp, $ecSecret, $ecPublic, $wrongPub, $kdfContext) === null);

// --- 4) تست‌های منفی امنیتی ---
// replay: همان بدنه/nonce دوباره
[$c2, $r2, , , $raw2, , , $sig2] = $reqConfigs();
// حالا دقیقاً همان درخواست را دوباره بفرست:
[$creplay] = (function () use ($base, $raw2, $sig2) {
    return http('POST', "{$base}/api/v1/configs", $raw2, [
        'Content-Type: application/json', 'X-Sig: ' . base64_encode($sig2),
    ]);
})();
check('replay همان nonce → 409', $creplay === 409);

// امضای خراب
$ecSecretB = random_bytes(32);
$tsB = (int) round(microtime(true) * 1000);
$nonceB = base64_encode(random_bytes(16));
$rawB = json_encode(['v' => 1, 'key_id' => $keyId, 'device_id' => $deviceId,
    'ec' => base64_encode(sodium_crypto_scalarmult_base($ecSecretB)), 'ts' => $tsB, 'nonce' => $nonceB], JSON_UNESCAPED_SLASHES);
[$cbad] = http('POST', "{$base}/api/v1/configs", $rawB, [
    'Content-Type: application/json', 'X-Sig: ' . base64_encode('garbage-signature'),
]);
check('امضای نامعتبر → 403', $cbad === 403);

// timestamp کهنه
$tsOld = (int) round(microtime(true) * 1000) - 5 * 60 * 1000;
$nonceO = base64_encode(random_bytes(16));
$rawO = json_encode(['v' => 1, 'key_id' => $keyId, 'device_id' => $deviceId,
    'ec' => base64_encode(sodium_crypto_scalarmult_base(random_bytes(32))), 'ts' => $tsOld, 'nonce' => $nonceO], JSON_UNESCAPED_SLASHES);
$stsO = "POST\n/api/v1/configs\n{$tsOld}\n{$nonceO}\n" . hash('sha256', $rawO);
openssl_sign($stsO, $sigO, $ec, OPENSSL_ALGO_SHA256);
[$cold] = http('POST', "{$base}/api/v1/configs", $rawO, [
    'Content-Type: application/json', 'X-Sig: ' . base64_encode($sigO),
]);
check('timestamp کهنه → 401', $cold === 401);

echo "\nنتیجه: \033[32m{$pass} PASS\033[0m / \033[31m{$fail} FAIL\033[0m\n";
exit($fail === 0 ? 0 : 1);
