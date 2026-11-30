<?php

namespace App\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AnalyticsController
{
    private const TIMEZONE = 'Asia/Tehran';

    public function summary(Request $request): JsonResponse
    {
        [$days, $first, $now] = $this->period($request);
        $activity = $this->activity($first, $now);

        // One row per active installation keeps long sessions from inflating version counts.
        $active = (clone $activity)->select('install_key')->distinct();
        $versions = DB::table('app_analytics_installs as i')
            ->leftJoinSub($active, 'a', 'a.install_key', '=', 'i.install_key')
            ->select('i.version')
            ->selectRaw('COUNT(*) as installations, COUNT(a.install_key) as active_installations')
            ->selectRaw('SUM(CASE WHEN i.has_reported THEN 1 ELSE 0 END) as reporting')
            ->groupBy('i.version')->orderByDesc('installations')->orderBy('i.version')->get();

        $daily = [];
        $dayCases = [];
        $cutoffs = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $first->addDays($i);
            $daily[] = ['date' => $date->toDateString(), 'opens' => 0, 'foreground_seconds' => 0, 'active_installations' => 0];
            $dayCases[] = "WHEN b.start < ? THEN {$i}";
            $cutoffs[] = $date->addDay()->timestamp;
        }

        // Local midnight is a UTC half-hour boundary in Tehran. Aggregate distinct
        // installations per local day inside the database, including repeat sessions.
        $perDay = (clone $activity)
            ->selectRaw('CASE '.implode(' ', $dayCases).' END AS day_index', $cutoffs)
            ->selectRaw('COUNT(DISTINCT b.install_key) AS active')
            ->groupBy('day_index')->get();
        foreach ($perDay as $row) {
            $daily[$row->day_index]['active_installations'] = (int) $row->active;
        }

        $hourly = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $hourly[] = ['hour' => $hour, 'opens' => 0, 'foreground_seconds' => 0];
        }

        // At most 48 aggregated rows per day cross the database boundary.
        $halfHours = (clone $activity)->select('b.start')
            ->selectRaw('SUM(b.opens) as opens, SUM(b.foreground_seconds) as seconds')
            ->groupBy('b.start')->get();
        $dayIndex = array_flip(array_column($daily, 'date'));
        foreach ($halfHours as $bucket) {
            $local = CarbonImmutable::createFromTimestamp((int) $bucket->start, self::TIMEZONE);
            $i = $dayIndex[$local->toDateString()];
            $daily[$i]['opens'] += (int) $bucket->opens;
            $daily[$i]['foreground_seconds'] += (int) $bucket->seconds;
            $hourly[$local->hour]['opens'] += (int) $bucket->opens;
            $hourly[$local->hour]['foreground_seconds'] += (int) $bucket->seconds;
        }

        $seconds = array_column($hourly, 'foreground_seconds');
        $highest = max($seconds);

        return response()->json([
            'timezone' => self::TIMEZONE,
            'days' => $days,
            'period_start' => $first->toDateString(),
            'period_end' => $now->toDateString(),
            'enrolled_installations' => (int) $versions->sum('installations'),
            'reporting_installations' => (int) $versions->sum('reporting'),
            'active_installations' => (int) $versions->sum('active_installations'),
            'opens' => array_sum(array_column($daily, 'opens')),
            'foreground_seconds' => array_sum($seconds),
            'versions' => $versions->map(fn ($v) => [
                'version' => $v->version,
                'installations' => (int) $v->installations,
                'active_installations' => (int) $v->active_installations,
            ]),
            'daily' => $daily,
            'hourly' => $hourly,
            'peak_hour' => $highest > 0 ? array_search($highest, $seconds, true) : null,
        ]);
    }

    public function installations(Request $request): JsonResponse
    {
        [$days, $first, $now] = $this->period($request);
        $request->validate(['page' => ['integer', 'min:1']]);
        $page = DB::table('app_analytics_installs')->orderBy('install_key')
            ->paginate(10, ['install_key', 'version', 'version_source', 'has_reported']);

        // Aggregate at most 48 wall-clock slots per installation on this page.
        $slot = $this->localSlotExpression($first, $now);
        $slots = $this->activity($first, $now)->whereIn('b.install_key', $page->getCollection()->pluck('install_key'))
            ->select('b.install_key')->selectRaw("{$slot} AS local_slot")
            ->selectRaw('SUM(b.opens) as opens, SUM(b.foreground_seconds) as seconds')
            ->groupBy('b.install_key', 'local_slot')->get();
        $usage = [];
        foreach ($slots as $row) {
            $id = $row->install_key;
            $usage[$id] ??= ['opens' => 0, 'seconds' => 0, 'hours' => array_fill(0, 24, 0)];
            $usage[$id]['opens'] += (int) $row->opens;
            $usage[$id]['seconds'] += (int) $row->seconds;
            $usage[$id]['hours'][intdiv((int) $row->local_slot, 3600)] += (int) $row->seconds;
        }

        $key = app('encrypter')->getKey();

        return response()->json([
            'timezone' => self::TIMEZONE,
            'days' => $days,
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'data' => $page->getCollection()->map(function ($row) use ($usage, $key) {
                $reported = (bool) $row->has_reported;
                $activity = $usage[$row->install_key] ?? null;

                return [
                    'alias' => substr(hash_hmac('sha256', 'analytics:installation:'.$row->install_key, $key), 0, 12),
                    'version' => $row->version,
                    'version_source' => $row->version_source,
                    'has_reported' => $reported,
                    'peak_hour' => $reported && $activity && $activity['seconds'] > 0
                        ? array_search(max($activity['hours']), $activity['hours'], true)
                        : null,
                    'opens' => $reported ? ($activity['opens'] ?? 0) : null,
                    'foreground_seconds' => $reported ? ($activity['seconds'] ?? 0) : null,
                ];
            }),
        ]);
    }

    private function localSlotExpression(CarbonImmutable $first, CarbonImmutable $now): string
    {
        // The only interpolated values are integer timestamps and offsets from tzdata.
        // Contemporary Tehran periods use a single offset; retain historical DST semantics.
        $offset = (string) $first->offset;
        $transitions = $first->getTimezone()->getTransitions($first->timestamp, $now->timestamp);
        foreach (array_slice($transitions, 1) as $change) {
            $offset = "CASE WHEN b.start < {$change['ts']} THEN {$offset} ELSE {$change['offset']} END";
        }

        return "((b.start + {$offset}) % 86400)";
    }

    private function period(Request $request): array
    {
        $validated = $request->validate(['days' => ['integer', 'between:1,30']]);
        $days = (int) ($validated['days'] ?? 7);
        $now = now(self::TIMEZONE)->toImmutable();

        return [$days, $now->startOfDay()->subDays($days - 1), $now];
    }

    private function activity(CarbonImmutable $first, CarbonImmutable $now): Builder
    {
        return DB::table('app_usage_buckets as b')->whereBetween('b.start', [$first->timestamp, $now->timestamp])
            ->where(fn (Builder $q) => $q->where('b.opens', '>', 0)->orWhere('b.foreground_seconds', '>', 0));
    }
}
