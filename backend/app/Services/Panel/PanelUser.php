<?php

namespace App\Services\Panel;

use Carbon\CarbonInterface;

/**
 * تصویر یک کاربر روی پنل VPN، مستقل از اینکه پنل چه محصولی است.
 *
 * حقیقتِ سهمیه اینجاست نه در دیتابیس ما: پنل است که ترافیک هر UUID را می‌شمارد
 * و کاربر را قطع می‌کند، پس هرچه اپ نشان می‌دهد فقط آینه‌ی همین مقادیر است.
 */
readonly class PanelUser
{
    public function __construct(
        public int $id,
        public string $username,
        /** active | disabled | limited | expired | on_hold */
        public string $status,
        public int $usedTraffic,
        /** null یا صفر یعنی نامحدود */
        public ?int $dataLimit,
        public ?CarbonInterface $expiresAt,
        public ?string $subscriptionUrl = null,
        public ?int $hwidLimit = null,
        public ?array $groupIds = null,
    ) {
    }

    public function isUnlimited(): bool
    {
        return $this->dataLimit === null || $this->dataLimit === 0;
    }

    /** بایت باقی‌مانده؛ null یعنی نامحدود. هرگز منفی برنمی‌گردد. */
    public function remainingBytes(): ?int
    {
        if ($this->isUnlimited()) {
            return null;
        }

        return max(0, $this->dataLimit - $this->usedTraffic);
    }

    /** درصد مصرف ۰ تا ۱۰۰؛ برای حالت نامحدود صفر. */
    public function usagePercent(): int
    {
        if ($this->isUnlimited()) {
            return 0;
        }

        return (int) min(100, round($this->usedTraffic / max(1, $this->dataLimit) * 100));
    }

    public function isActive(): bool
    {
        return $this->status === 'active' || $this->status === 'on_hold';
    }

    /** یعنی سهمیه تمام شده — همان حالتی که باید گیت «تبلیغ ببین» فعال شود. */
    public function isLimited(): bool
    {
        return $this->status === 'limited';
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired';
    }

    /**
     * آیا دوره تمام شده و باید تمدید شود؟
     *
     * فقط از روی وضعیت نه: پاسارگارد فقط کاربرِ «active» را به expired می‌برد. کسی
     * که روز ۲۰ حجمش تمام شد «limited» می‌ماند و بدون این، روز ۳۱ هیچ‌وقت تمدید
     * نمی‌شد. disabled (تصمیم ادمین) و on_hold هرگز تمدید نمی‌شوند.
     */
    public function needsRenewal(): bool
    {
        if ($this->status === 'expired') {
            return true;
        }

        return $this->status === 'limited' && $this->expiresAt !== null && $this->expiresAt->isPast();
    }

    /**
     * آرایه‌ی ساده برای کش. شیء را مستقیم کش نمی‌کنیم: cache.serializable_classes
     * خاموش است (سخت‌سازی در برابر gadget chain) و شیء از کش دیتابیس به شکل
     * __PHP_Incomplete_Class برمی‌گشت — یعنی کش هرگز hit نمی‌شد.
     */
    public function toCacheArray(): array
    {
        return [
            'id'       => $this->id,
            'username' => $this->username,
            'status'   => $this->status,
            'used'     => $this->usedTraffic,
            'limit'    => $this->dataLimit,
            'expires'  => $this->expiresAt?->getTimestamp(),
            'sub_url'  => $this->subscriptionUrl,
            'hwid'     => $this->hwidLimit,
            'groups'   => $this->groupIds,
        ];
    }

    public static function fromCacheArray(mixed $a): ?self
    {
        if (! is_array($a) || ! isset($a['id'], $a['username'], $a['status'])) {
            return null;
        }

        return new self(
            id: (int) $a['id'],
            username: (string) $a['username'],
            status: (string) $a['status'],
            usedTraffic: (int) ($a['used'] ?? 0),
            dataLimit: isset($a['limit']) ? (int) $a['limit'] : null,
            expiresAt: isset($a['expires']) ? \Carbon\Carbon::createFromTimestamp((int) $a['expires']) : null,
            subscriptionUrl: $a['sub_url'] ?? null,
            groupIds: $a['groups'] ?? null,
            hwidLimit: isset($a['hwid']) ? (int) $a['hwid'] : null,
        );
    }

    /** خروجی امن برای فرستادن به اپ (هیچ لینک ساب یا شناسه‌ی داخلی‌ای لو نمی‌رود). */
    public function toClientArray(): array
    {
        return [
            'status'         => $this->status,
            'used_bytes'     => $this->usedTraffic,
            'limit_bytes'    => $this->isUnlimited() ? null : $this->dataLimit,
            'remaining_bytes' => $this->remainingBytes(),
            'usage_percent'  => $this->usagePercent(),
            'expires_at'     => $this->expiresAt?->toIso8601String(),
        ];
    }
}
