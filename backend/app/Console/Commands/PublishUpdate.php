<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PublishUpdate extends Command
{
    protected $signature = 'vpn:publish-update {version?} {sha256?} {--claim} {--fetch-failed}';

    protected $description = 'بررسی فایل انتشار و اعلام نسخهٔ آمادهٔ دانلود به برنامه';

    public function handle(): int
    {
        $job = DB::table('app_update_publication')->where('id', 1);
        if ($this->option('claim')) {
            // A killed worker leaves "running"; the next systemd invocation resumes it.
            return DB::transaction(function () use ($job) {
                if (! in_array((clone $job)->lockForUpdate()->value('status'), ['queued', 'running'], true)) {
                    return 3;
                }
                $job->update(['status' => 'running', 'message' => 'در حال آماده‌سازی و بررسی دانلود عمومی نسخه.']);
                return self::SUCCESS;
            });
        }
        if ($this->option('fetch-failed')) {
            $job->update(['status' => 'failed', 'message' => 'دریافت یا تأیید فایل انتشار از گیت انجام نشد.']);
            return self::SUCCESS;
        }

        $version = (string) $this->argument('version');
        $sha256 = (string) $this->argument('sha256');
        if (! preg_match('/^\d+\.\d+\.\d+$/D', $version) || ! preg_match('/^[0-9a-f]{64}$/D', $sha256)) {
            return self::INVALID;
        }
        $base = rtrim(config('app.url'), '/');
        $url = "$base/downloads/ParsashonamVPN-$version.apk";
        $file = tmpfile();
        try {
            if (parse_url($base, PHP_URL_SCHEME) !== 'https' || ! $file) {
                throw new RuntimeException('آدرس عمومی HTTPS و فضای فایل موقت سرور را بررسی کن.');
            }
            $response = Http::withoutRedirecting()->connectTimeout(8)->timeout(120)
                ->withOptions(['sink' => $file])->get($url);
            rewind($file);
            $digest = hash_init('sha256');
            hash_update_stream($digest, $file);
            if (! $response->ok() || hash_final($digest) !== $sha256) {
                throw new RuntimeException('دانلود عمومی APK با فایل انتشار مطابقت ندارد.');
            }
            DB::transaction(function () use ($version, $url, $job) {
                $settings = AppSetting::query()->lockForUpdate()->first() ?? AppSetting::current();
                foreach ([$settings->latest_version, $settings->min_version] as $existing) {
                    if ($existing && version_compare($version, $existing, '<')) {
                        throw new RuntimeException('شمارهٔ نسخه از نسخهٔ اعلام‌شده یا حداقل نسخهٔ مجاز قدیمی‌تر است.');
                    }
                }
                // Only publish the offer. The admin controls the minimum version and installation policy.
                $settings->update(['latest_version' => $version, 'update_url' => $url]);
                $job->update(['status' => 'published', 'version' => $version,
                    'message' => "نسخهٔ $version آماده است. کاربران نسخه‌های قدیمی‌تر هنگام ورود پیشنهاد آپدیت می‌بینند."]);
            });
            $this->info($url);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $message = $e::class === RuntimeException::class ? $e->getMessage() : 'بررسی دانلود یا ثبت نسخه کامل نشد.';
            $job->update(['status' => 'failed', 'message' => $message]);
            $this->error($message);
            return self::FAILURE;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }
}
