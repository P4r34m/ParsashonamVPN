<?php

namespace App\Console\Commands;

use App\Models\ServerKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * manifest کلید عمومی که داخل APK امبد می‌شود را می‌سازد.
 * فقط شامل کلیدهای عمومی است — هیچ رازی. (امضای Ed25519 root در فاز بعد اضافه می‌شود.)
 */
class VpnManifest extends Command
{
    protected $signature = 'vpn:manifest {--write : نوشتن در storage/app/manifest.json}';

    protected $description = 'ساخت manifest کلیدهای عمومی برای امبد در اپ';

    public function handle(): int
    {
        $keys = ServerKey::whereIn('status', ['active', 'next'])
            ->orderByDesc('key_id')
            ->get(['key_id', 'x25519_public', 'status']);

        if ($keys->isEmpty()) {
            $this->error('هیچ کلیدی وجود ندارد. اجرا کن: php artisan vpn:keygen');
            return self::FAILURE;
        }

        $manifest = [
            'version'   => 1,
            'kdf'       => (string) config('vpn.kdf_context'),
            'keys'      => $keys->map(fn ($k) => [
                'key_id' => $k->key_id,
                's_pub'  => $k->x25519_public,
                'status' => $k->status,
            ])->all(),
        ];

        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($this->option('write')) {
            Storage::put('manifest.json', $json);
            $this->info('نوشته شد: storage/app/manifest.json');
        }

        $this->line($json);

        return self::SUCCESS;
    }
}
