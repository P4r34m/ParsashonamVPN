<?php

namespace App\Services\Admin;

use App\Models\AppSetting;
use App\Models\Device;
use App\Models\SupportConversation;
use App\Services\Panel\PanelDriver;
use App\Services\Panel\PanelException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

final class SupportSubscription
{
    /** A support lookup only reads the currently linked account, even if it is expired or missing. */
    public function read(SupportConversation $chat): array
    {
        $device = Device::find($chat->device_id);
        if (! $device?->panel_username || ! $device->panel_user_id) {
            return ['notice' => 'برای این نصب اشتراکی ثبت نشده است.'];
        }

        $settings = AppSetting::current();
        if (! $settings->panel_enabled || blank($settings->panel_base_url) || blank($settings->panel_api_key)) {
            return ['notice' => 'اتصال به پنل اشتراک فعال نیست.'];
        }

        try {
            $user = app(PanelDriver::class)->getUser($device->panel_username);
        } catch (PanelException) {
            return ['notice' => 'دریافت اطلاعات فعلی اشتراک از پنل ممکن نشد.'];
        }

        if ($user === null || $user->id !== $device->panel_user_id || $user->username !== $device->panel_username) {
            return ['notice' => 'اشتراک ثبت‌شده برای این نصب در پنل پیدا نشد.'];
        }

        return [
            'username' => $user->username,
            'status' => match ($user->status) {
                'active' => 'فعال', 'disabled' => 'غیرفعال', 'limited' => 'حجم تمام شده',
                'expired' => 'منقضی', 'on_hold' => 'در انتظار شروع', default => $user->status,
            },
            'used' => $user->usedTraffic,
            'limit' => $user->isUnlimited() ? null : $user->dataLimit,
            'remaining' => $user->remainingBytes(),
            'expires' => $user->expiresAt?->getTimestamp(),
            'url' => $this->link($user->subscriptionUrl, $settings->panel_base_url),
        ];
    }

    private function link(?string $value, string $panel): ?string
    {
        if (blank($value) || preg_match('/[\x00-\x20\x7f\\\\]/', $value) || str_starts_with($value, '//')) {
            return null;
        }
        try {
            $url = new Uri($value);
            if ($url->getScheme() === '' && str_starts_with($value, '/')) {
                $url = UriResolver::resolve(new Uri($panel), $url);
            }

            return in_array($url->getScheme(), ['http', 'https'], true) && $url->getHost() !== '' && $url->getUserInfo() === ''
                ? (string) $url : null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
