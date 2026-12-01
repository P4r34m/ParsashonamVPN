<?php

namespace App\Services\Support;

use DateTimeImmutable;
use Illuminate\Validation\ValidationException;

/** Accepted fields mirror DiagnosticLog.requestedReport in the app. */
final class DiagnosticReport
{
    private const FAILURE = '(?:NET-(?:OFF|DNS|REF|UNR|TMO|SLOW|RST|PORTAL)|TLS(?:-PIN)?|CLOCK|'
        .'DEV-(?:AUTH|ATT|OFF|KEY|STORE|INT)|SUB-(?:QUOTA|OFF)|API-(?:DENY|RATE|DOWN|ERR|SYNC|409)|'
        .'APP-(?:OLD|CRYPTO|FILES)|ENV|SRV-(?:NONE|SILENT)|VPN-(?:PERM|AD|CFG|START|DATA|DROP|STOP)|'
        .'LINK|CANCEL|UNK)(?:-[1-5][0-9]{2})?';

    private const EVENTS = [
        '/api/v1/(?:settings|configs|quota|enroll(?:/challenge)?|ads/ticket) route=(?:system|physical|mobile|wifi|selecting)'
            .'(?: http=[1-5][0-9]{2})?(?: '.self::FAILURE.')?(?: ref=[a-fA-F0-9]{12})?',
        'configs source=(?:manual|panel|public|last_good|unknown) count=[0-9]+ public=[0-9]+',
        'configs failure='.self::FAILURE.' retained=[0-9]+',
        'quota available=(?:true|false|unknown)',
        'connected-delay (?:[0-9]+ms|no-response)',
        'real-delay results=[0-9]+ responded=[0-9]+ direct-unavailable=[0-9]+',
        'tunnel (?:connected|disconnected|stopped-by-app)',
        'tunnel-service (?:START_REQUEST|FOREGROUND_READY|CORE_START_FAILED|CORE_SHUTDOWN|TUN_UNAVAILABLE|'
            .'TUN_START_FAILED|TUN_READY|TUN_HELPER_FAILED|STOP_REQUEST|ANDROID_REVOKED)',
    ];

    public static function validate(string $report, array $levels, int $sentAt): void
    {
        $lines = explode("\n", $report);
        $header = array_shift($lines);
        if (! preg_match('~\AParsashonam VPN [0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}\z~', $header) || ! $lines
            || strlen(mb_convert_encoding($report, 'UTF-16LE', 'UTF-8')) > 5600) {
            self::invalid();
        }
        if ($lines === ['رویدادی برای نمایش نیست.'] || $lines === ['No matching events.']) {
            return;
        }

        $eventPattern = '~\A(?:'.implode('|', self::EVENTS).')\z~';
        foreach ($lines as $line) {
            if (! preg_match('~\A([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}) UTC(Z|[+-](?:0[0-9]|1[0-4]):[0-5][0-9])  \[(INFO|WARNING|ERROR)\] (.+)\z~', $line, $match)
                || ! in_array(strtolower($match[3]), $levels, true) || ! preg_match($eventPattern, $match[4])) {
                self::invalid();
            }
            $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:sP', $match[1].$match[2]);
            if (! $at || DateTimeImmutable::getLastErrors() || $at->getTimestamp() > $sentAt || $at->getTimestamp() <= $sentAt - 86400) {
                self::invalid();
            }
        }
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['report' => 'The report must contain recent app diagnostics for the requested levels.']);
    }
}
