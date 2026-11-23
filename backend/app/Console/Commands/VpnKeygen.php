<?php

namespace App\Console\Commands;

use App\Models\ServerKey;
use App\Services\Security\ConfigEnvelope;
use Illuminate\Console\Command;

class VpnKeygen extends Command
{
    protected $signature = 'vpn:keygen {--next : ثبت به‌عنوان کلید «next» (چرخش پلکانی) به‌جای فعال کردن فوری}';

    protected $description = 'تولید جفت‌کلید استاتیک X25519 سرور';

    public function handle(): int
    {
        [$secret, $public] = ConfigEnvelope::generateStaticKeypair();

        $nextKeyId = (int) (ServerKey::max('key_id') ?? 0) + 1;
        $staged = (bool) $this->option('next');

        // چرخش پلکانی: با --next کلید جدید فقط در manifest منتشر می‌شود؛ کلید فعال دست‌نخورده
        // می‌ماند تا کلاینت‌ها S_pub جدید را دریافت کنند. سپس با فعال‌سازی، سرور با آن seal می‌کند.
        if (! $staged) {
            ServerKey::where('status', 'active')
                ->update(['status' => 'retired', 'retire_after' => now()->addDays(7)]);
        }

        ServerKey::create([
            'key_id'        => $nextKeyId,
            'x25519_public' => base64_encode($public),
            'x25519_secret' => base64_encode($secret), // کست encrypted در مدل رمزش می‌کند
            'status'        => $staged ? 'next' : 'active',
        ]);

        $this->info('✅ کلید استاتیک سرور ساخته شد ('.($staged ? 'next / پلکانی' : 'active').').');
        $this->newLine();
        $this->line("key_id: <fg=yellow>{$nextKeyId}</>");
        $this->line('S_pub (base64) — این را داخل APK قرار بده:');
        $this->line('<fg=green>'.base64_encode($public).'</>');

        sodium_memzero($secret);

        return self::SUCCESS;
    }
}
