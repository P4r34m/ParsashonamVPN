<?php

namespace App\Logging;

use App\Services\Telegram\TelegramNotifier;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;

/** کارخانه‌ی کانال «telegram» (درایور custom لاراول). */
class CreateTelegramLogger
{
    /** @param  array<string, mixed>  $config */
    public function __invoke(array $config): LoggerInterface
    {
        return new Logger(
            'telegram',
            [new TelegramHandler(app(TelegramNotifier::class), $config['level'] ?? 'error')],
            [new PsrLogMessageProcessor()],
        );
    }
}
