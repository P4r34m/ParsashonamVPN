<div style="padding-block:.65rem" x-data="{ copied: false }">
    @if (isset($snapshot['notice']))
        <p role="status">{{ $snapshot['notice'] }}</p>
    @elseif ($snapshot)
        @php
            $amount = static fn (?int $bytes) => $bytes === null ? 'نامحدود' : \Illuminate\Support\Number::fileSize($bytes, precision: 2);
            $expiry = isset($snapshot['expires']) ? \Carbon\CarbonImmutable::createFromTimestamp($snapshot['expires'])->tz('Asia/Tehran') : null;
        @endphp
        <dl style="display:grid;grid-template-columns:auto 1fr;gap:.25rem .9rem">
            <dt>کاربر پنل</dt><dd><bdi>{{ $snapshot['username'] }}</bdi></dd>
            <dt>وضعیت</dt><dd>{{ $snapshot['status'] }}</dd>
            <dt>حجم کل</dt><dd><bdi>{{ $amount($snapshot['limit']) }}</bdi></dd>
            <dt>مصرف‌شده</dt><dd><bdi>{{ $amount($snapshot['used']) }}</bdi></dd>
            <dt>باقی‌مانده</dt><dd><bdi>{{ $amount($snapshot['remaining']) }}</bdi></dd>
            <dt>زمان باقی‌مانده</dt><dd>{{ $expiry ? ($expiry->isFuture() ? $expiry->locale('fa')->diffForHumans(['parts' => 2, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]) : 'به پایان رسیده') : 'بدون انقضا' }}</dd>
            @if ($expiry)
                <dt>پایان (تهران)</dt><dd><bdi>{{ $expiry->format('Y/m/d H:i') }}</bdi></dd>
            @endif
        </dl>
        @if ($snapshot['url'])
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;margin-top:.75rem">
                <x-filament::link :href="$snapshot['url']" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">باز کردن لینک اشتراک</x-filament::link>
                <x-filament::button size="sm" color="gray" type="button" x-on:click="(async () => {
                    copied = false;
                    try {
                        await navigator.clipboard.writeText($refs.link.value);
                        copied = true;
                        setTimeout(() => copied = false, 2000);
                    } catch {
                        $refs.link.hidden = false;
                        $refs.link.focus();
                        $refs.link.select();
                    }
                })()">
                    کپی لینک اشتراک
                </x-filament::button>
                <span x-cloak x-show="copied" role="status">کپی شد.</span>
                <input hidden readonly x-ref="link" dir="ltr" aria-label="لینک اشتراک" value="{{ $snapshot['url'] }}" />
            </div>
        @else
            <p>لینک قابل باز کردن از پنل دریافت نشد.</p>
        @endif
    @endif
</div>
