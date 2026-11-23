<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * فراخوانی متدهای Bot API برای بات دوطرفه (getUpdates، createForumTopic، پاسخ به ادمین).
 *
 * هرگز استثنا نمی‌دهد و هرگز لاگ نمی‌کند: پیام ConnectionException آدرس کامل و در
 * نتیجه توکن را دارد، و Log::error از این مسیر مستقیم به همین بات برمی‌گشت.
 * خروجی همیشه یک آرایه‌ی ساده است که متن خطایش از توکن پاک شده.
 */
final class TelegramApi
{
    public function __construct(
        private readonly string $token,
        private readonly string $apiBase,
    ) {
    }

    public static function fromSettings(TelegramSettings $settings): ?self
    {
        return filled($settings->token) ? new self((string) $settings->token, $settings->apiBase) : null;
    }

    /** شناسه‌ی عددی خودِ بات همان بخش قبل از «:» در توکن است؛ بدون getMe. */
    public function botId(): ?int
    {
        $id = strstr($this->token, ':', true);

        return $id !== false && ctype_digit($id) ? (int) $id : null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{ok: bool, status: int, result: mixed, description: string, retry_after: int|null}
     */
    public function call(string $method, array $params = [], ?int $timeout = null): array
    {
        try {
            $res = Http::timeout($timeout ?? (int) config('telegram.timeout', 4))
                ->connectTimeout((int) config('telegram.connect_timeout', 2))
                ->asJson()
                ->post("{$this->apiBase}/bot{$this->token}/{$method}", $params === [] ? (object) [] : $params);

            $retry = $res->json('parameters.retry_after');

            return [
                'ok'          => $res->successful() && $res->json('ok') === true,
                'status'      => $res->status(),
                'result'      => $res->json('result'),
                'description' => $this->scrub((string) ($res->json('description') ?? 'HTTP ' . $res->status())),
                'retry_after' => is_numeric($retry) ? (int) $retry : null,
            ];
        } catch (Throwable $e) {
            return [
                'ok'          => false,
                'status'      => 0,
                'result'      => null,
                'description' => 'ارتباط با تلگرام برقرار نشد: ' . $this->scrub($e->getMessage()),
                'retry_after' => null,
            ];
        }
    }

    /** پاسخ HTML به یک چت/تاپیک؛ پیش‌نمایش لینک همیشه خاموش. */
    public function sendHtml(string $chatId, string $html, ?int $threadId = null, ?int $replyTo = null): array
    {
        $payload = [
            'chat_id'              => $chatId,
            'text'                 => $html,
            'parse_mode'           => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($threadId !== null) {
            $payload['message_thread_id'] = $threadId;
        }
        if ($replyTo !== null) {
            // اگر پیامِ دستور پاک شده باشد، پاسخ باز هم برسد
            $payload['reply_parameters'] = ['message_id' => $replyTo, 'allow_sending_without_reply' => true];
        }

        return $this->call('sendMessage', $payload);
    }

    private function scrub(string $text): string
    {
        $text = str_replace($this->token, '[redacted]', $text);

        return mb_substr(TelegramFormatter::redact($text), 0, 200);
    }
}
