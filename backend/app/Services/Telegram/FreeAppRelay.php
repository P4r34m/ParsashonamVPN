<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use Illuminate\Support\Facades\DB;

/** Local durable outbox drained by the authenticated FreeV2RayBot installation. */
final class FreeAppRelay
{
    public const BATCH = 20;
    public const CAPACITY = 1000;

    public static function destination(): ?object
    {
        return DB::table('free_app_relay')->where('id', 1)->whereNotNull('chat_id')->first();
    }

    public static function poll(string $chatId, int $threadId): array
    {
        $batch = DB::transaction(function () use ($chatId, $threadId) {
            $relay = DB::table('free_app_relay')->where('id', 1)->lockForUpdate()->firstOrFail();
            if ($relay->chat_id === null) {
                AppSetting::current()->forceFill(['telegram_enabled' => true])->saveQuietly();
            }
            if ($relay->chat_id !== $chatId || (int) $relay->thread_id !== $threadId) {
                DB::table('free_app_relay')->where('id', 1)->update(['chat_id' => $chatId, 'thread_id' => $threadId]);
            }

            // No destination is attached to an item. The bot delivers to its current report topic.
            return DB::table('free_app_notifications')->orderBy('id')->limit(self::BATCH)->get(['id', 'html'])->all();
        }, 5);
        TelegramSettings::flush();

        return $batch;
    }

    public static function enqueue(string $html): void
    {
        DB::transaction(function () use ($html) {
            DB::table('free_app_relay')->where('id', 1)->lockForUpdate()->firstOrFail();
            DB::table('free_app_notifications')->insert(['html' => $html, 'created_at' => now()]);

            // Retain the latest CAPACITY alerts, even across prolonged relay outages.
            $cutoff = DB::table('free_app_notifications')->orderByDesc('id')->offset(self::CAPACITY)->value('id');
            if ($cutoff !== null) {
                DB::table('free_app_notifications')->where('id', '<=', $cutoff)->delete();
            }
        }, 5);
    }

    public static function acknowledge(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            if (DB::table('free_app_notifications')->whereIn('id', $ids)->delete()) {
                AppSetting::query()->first()?->forceFill([
                    'telegram_last_ok_at' => now(), 'telegram_last_error' => null,
                ])->saveQuietly();
            }
        }, 5);
    }
}
