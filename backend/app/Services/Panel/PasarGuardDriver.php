<?php

namespace App\Services\Panel;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * درایور پنل پاسارگارد (نسخه‌ی ۳).
 *
 * دو تصمیم مهم:
 *  ۱) احراز هویت با API Key (هدر X-Api-Key) نه JWT، چون JWT منقضی می‌شود و یک
 *     بک‌اند دائمی نباید هر چند ساعت دوباره لاگین کند. اگر ادمین به‌جای کلید یک
 *     توکن داد، به Bearer برمی‌گردیم.
 *  ۲) برای افزودن حجم/زمان از endpointهای bulk با «دلتا» استفاده می‌کنیم نه
 *     read-modify-write، تا دو تبلیغ هم‌زمان همدیگر را بازنویسی نکنند.
 */
class PasarGuardDriver implements PanelDriver
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeout = 10,
    ) {
    }

    // ---------------------------------------------------------------- کاربر

    public function createUser(
        string $username,
        ?int $dataLimitBytes,
        ?CarbonInterface $expiresAt,
        array $groupIds = [],
        ?int $onHoldSeconds = null,
    ): PanelUser {
        if ($groupIds === []) {
            // پاسارگارد بدون گروه ساخت کاربر را با ۴۲۲ رد می‌کند
            throw new PanelException('هیچ گروهی برای کاربران جدید در تنظیمات انتخاب نشده است.', 422);
        }

        $payload = [
            'username'   => $username,
            'data_limit' => $dataLimitBytes ?? 0,   // صفر = نامحدود
            'group_ids'  => array_values(array_map('intval', $groupIds)),
            // خالی می‌گذاریم تا پنل خودش برای همه‌ی پروتکل‌ها UUID بسازد
            'proxy_settings' => new \stdClass(),
            'note'       => 'FreeVPN app',
        ];

        if ($onHoldSeconds !== null && $onHoldSeconds > 0) {
            // مدت از «اولین اتصال» شروع می‌شود — بدون نیاز به کرون سمت ما
            $payload['status'] = 'on_hold';
            $payload['on_hold_expire_duration'] = $onHoldSeconds;
        } else {
            $payload['status'] = 'active';
            $payload['expire'] = $expiresAt?->getTimestamp() ?? 0; // صفر = بی‌انقضا
        }

        $res = $this->http('POST', '/api/user', $payload);

        // ۴۰۹ یعنی از قبل ساخته شده؛ همان را برگردان تا فراخواننده دوباره تلاش نکند
        if ($res->status() === 409) {
            $existing = $this->getUser($username);
            if ($existing !== null) {
                return $existing;
            }
        }

        return $this->toUser($this->json($res));
    }

    public function getUser(string $username): ?PanelUser
    {
        $res = $this->http('GET', '/api/user/' . rawurlencode($username));

        if ($res->status() === 404) {
            return null;
        }

        return $this->toUser($this->json($res));
    }

    public function updateUser(
        string $username,
        ?CarbonInterface $expiresAt = null,
        ?int $dataLimitBytes = null,
        ?string $status = null,
        bool $clearExpire = false,
        ?array $groupIds = null,
    ): PanelUser {
        // در پاسارگارد فیلدِ غایب یعنی «دست نزن»؛ پس فقط آنچه داده شده فرستاده می‌شود.
        // expire=0 یعنی بی‌انقضا و فقط با clearExpire صریح فرستاده می‌شود.
        $payload = array_filter([
            'expire'     => $clearExpire ? 0 : $expiresAt?->getTimestamp(),
            'data_limit' => $dataLimitBytes,
            'status'     => $status,
            'group_ids'  => $groupIds,
        ], static fn ($v) => $v !== null);

        return $this->toUser($this->json(
            $this->http('PUT', '/api/user/' . rawurlencode($username), $payload),
        ));
    }

    // ------------------------------------------------------- دلتای اتمیک

    public function addQuotaBytes(int $panelUserId, int $deltaBytes): void
    {
        if ($deltaBytes === 0) {
            return;
        }
        $this->bulk('/api/users/bulk/data_limit', $panelUserId, $deltaBytes);
    }

    public function addSeconds(int $panelUserId, int $deltaSeconds): void
    {
        if ($deltaSeconds === 0) {
            return;
        }
        $this->bulk('/api/users/bulk/expire', $panelUserId, $deltaSeconds);
    }

    /**
     * هشدار: نام فیلد دقیقاً «users» است. مستندات داخلی پنل «user_ids» نوشته و
     * اگر آن را بفرستیم پنل بدون خطا فیلتر را خالی می‌بیند و دلتا را روی
     * *همه‌ی* کاربران اعمال می‌کند. این تابع تنها جای ارسال bulk است تا این
     * اشتباه در جای دیگری تکرار نشود.
     */
    private function bulk(string $path, int $panelUserId, int $amount): void
    {
        $this->json($this->http('POST', $path, [
            'users'     => [$panelUserId],
            'amount'    => $amount,
            'admins'    => [],
            'group_ids' => [],
            'status'    => [],
            'dry_run'   => false,
        ]));
    }

    // ------------------------------------------------------------ چرخش

    public function revokeSub(string $username): PanelUser
    {
        $res = $this->http('POST', '/api/user/' . rawurlencode($username) . '/revoke_sub');

        return $this->toUser($this->json($res));
    }

    public function resetUsage(string $username): void
    {
        $this->json($this->http('POST', '/api/user/' . rawurlencode($username) . '/reset'));
    }

    // ---------------------------------------------------------- کانفیگ‌ها

    public function fetchConfigs(int $panelUserId): array
    {
        $res = $this->http('GET', "/api/user/{$panelUserId}/subscription/links_base64");
        $this->assertOk($res);

        $decoded = base64_decode(trim($res->body()), true);
        if ($decoded === false) {
            // بعضی نسخه‌ها متن خام برمی‌گردانند
            $decoded = $res->body();
        }

        $lines = preg_split('/\R+/', trim($decoded)) ?: [];

        return array_values(array_filter(
            array_map('trim', $lines),
            static fn (string $l) => $l !== '' && str_contains($l, '://'),
        ));
    }

    // ------------------------------------------------------------ گروه‌ها

    public function listGroups(): array
    {
        // نام این مسیر بین نسخه‌ها فرق کرده؛ هر دو شکل را امتحان می‌کنیم تا
        // ادمین مجبور نباشد نسخه‌ی پنل را دستی به ما بگوید.
        foreach (['/api/groups', '/api/group'] as $path) {
            $res = $this->http('GET', $path);
            if (in_array($res->status(), [404, 405], true)) {
                continue;
            }
            $this->assertOk($res);

            $body = $res->json();
            $rows = is_array($body) ? ($body['items'] ?? $body['groups'] ?? $body) : null;
            if (! is_array($rows)) {
                continue; // HTML یا چیز دیگری؛ این مسیر API نیست
            }

            // یک پاسخ JSON معتبر = پنل جواب داد، حتی اگر گروهی نداشته باشد
            $out = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $out[(int) $row['id']] = (string) ($row['name'] ?? $row['title'] ?? ('گروه ' . $row['id']));
                }
            }

            return $out;
        }

        // هیچ مسیری جواب API نداد: آدرس غلط است (مثلاً با /dashboard)، نه «وصل ولی بی‌گروه»
        throw PanelException::notFound('API گروه‌ها — آدرس پنل را بررسی کن (نباید /dashboard داشته باشد)');
    }

    public function testConnection(): string
    {
        $groups = $this->listGroups();

        return $groups === []
            ? 'اتصال برقرار شد، ولی هیچ گروهی روی پنل پیدا نشد.'
            : 'اتصال برقرار است — ' . count($groups) . ' گروه پیدا شد.';
    }

    // ------------------------------------------------------------- داخلی

    /**
     * تنها نقطه‌ی ارسال درخواست. قطعی شبکه (ConnectionException) را به
     * PanelException تبدیل می‌کند تا لایه‌ی بالا بتواند fail-soft شود و به
     * کانفیگ‌های کش‌شده برگردد، به‌جای اینکه کل درخواستِ اپ با 500 بترکد.
     */
    private function http(string $method, string $path, array $data = []): Response
    {
        try {
            return $this->request()->send($method, $path, $data === []
                ? []
                : ($method === 'GET' ? ['query' => $data] : ['json' => $data]));
        } catch (ConnectionException $e) {
            throw PanelException::unreachable($e->getMessage());
        }
    }

    private function request(): PendingRequest
    {
        $client = Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->timeout($this->timeout)
            ->connectTimeout(5)
            // فقط GETِ خوانشی دوباره فرستاده می‌شود. POSTها (دلتای حجم، revoke، reset،
            // ساخت کاربر) تکرارپذیر نیستند: پاسخِ ۵۰۲ پروکسی یا تایم‌اوت *بعد از* اجرا
            // یعنی تکرار = دو برابر حجم برای یک تبلیغ.
            ->retry(2, 200, when: static fn (?\Throwable $e, $req = null, ?string $method = null) => $method === 'GET'
                && ($e instanceof ConnectionException
                    || ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->serverError())), throw: false)
            ->acceptJson();

        // کلیدهای پاسارگارد با pg_key_ شروع می‌شوند؛ هر چیز دیگری را JWT فرض می‌کنیم
        return str_starts_with($this->apiKey, 'pg_key_')
            ? $client->withHeaders(['X-Api-Key' => $this->apiKey])
            : $client->withToken($this->apiKey);
    }

    /** پاسخ را اعتبارسنجی و به آرایه تبدیل می‌کند. */
    private function json(Response $res): array
    {
        $this->assertOk($res);

        $data = $res->json();
        if (! is_array($data)) {
            // وگرنه یک صفحه‌ی HTML با ۲۰۰ «موفق» حساب می‌شد و کاربری با id=0 می‌ساخت
            throw PanelException::http($res->status(), 'پاسخ JSON نبود: ' . mb_substr($res->body(), 0, 120));
        }

        return $data;
    }

    private function assertOk(Response $res): void
    {
        if ($res->successful()) {
            return;
        }

        throw match ($res->status()) {
            401, 403 => PanelException::unauthorized('کلید API معتبر نیست یا دسترسی کافی ندارد.'),
            404      => PanelException::notFound($res->effectiveUri()?->getPath() ?? 'منبع'),
            default  => PanelException::http($res->status(), $res->body()),
        };
    }

    private function toUser(array $d): PanelUser
    {
        $expire = $d['expire'] ?? null;

        if ((int) ($d['id'] ?? 0) <= 0 || ($d['username'] ?? '') === '') {
            throw new PanelException('پنل شناسه یا نام کاربر را برنگرداند.', 502);
        }

        return new PanelUser(
            id: (int) ($d['id'] ?? 0),
            username: (string) ($d['username'] ?? ''),
            status: (string) ($d['status'] ?? 'active'),
            usedTraffic: (int) ($d['used_traffic'] ?? 0),
            dataLimit: isset($d['data_limit']) ? (int) $d['data_limit'] : null,
            // پاسارگارد ISO برمی‌گرداند ولی نسخه‌های قدیمی‌تر عدد یونیکس می‌دادند
            expiresAt: $this->parseExpire($expire),
            subscriptionUrl: $d['subscription_url'] ?? null,
            groupIds: is_array($d['group_ids'] ?? null) ? array_map('intval', $d['group_ids']) : null,
            hwidLimit: isset($d['hwid_limit']) ? (int) $d['hwid_limit'] : null,
        );
    }

    private function parseExpire(mixed $expire): ?Carbon
    {
        if ($expire === null || $expire === 0 || $expire === '0' || $expire === '') {
            return null; // بی‌انقضا
        }

        try {
            return is_numeric($expire)
                ? Carbon::createFromTimestamp((int) $expire)
                : Carbon::parse((string) $expire);
        } catch (\Throwable) {
            return null;
        }
    }
}
