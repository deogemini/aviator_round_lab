<?php

namespace App\Forecasting;

use App\Models\CoverageInterval;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Tracks periods (in provider time) during which a stream was continuously observed.
 * Any two events further apart than the gap threshold split coverage. Out-of-order events merge
 * into the right interval. A window is only scorable when one interval covers it completely.
 */
class CoverageService
{
    public function gapSeconds(Stream $stream): int
    {
        return $stream->coverage_gap_seconds ?? (int) config('lab.coverage_gap_seconds');
    }

    public function observe(Stream $stream, CarbonImmutable $at): void
    {
        $gap = $this->gapSeconds($stream);

        $touching = CoverageInterval::query()
            ->where('stream_id', $stream->id)
            ->where('ends_at', '>=', $at->subSeconds($gap))
            ->where('starts_at', '<=', $at->addSeconds($gap))
            ->orderBy('starts_at')
            ->get();

        if ($touching->isEmpty()) {
            CoverageInterval::query()->create(['stream_id' => $stream->id, 'starts_at' => $at, 'ends_at' => $at]);

            return;
        }

        $keep = $touching->first();
        $start = $touching->min(fn (CoverageInterval $i) => $i->starts_at);
        $end = $touching->max(fn (CoverageInterval $i) => $i->ends_at);

        $keep->update([
            'starts_at' => $start->min($at),
            'ends_at' => $end->max($at),
        ]);

        if ($touching->count() > 1) {
            CoverageInterval::query()->whereIn('id', $touching->skip(1)->pluck('id'))->delete();
        }
    }

    public function covers(int $streamId, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return CoverageInterval::query()
            ->where('stream_id', $streamId)
            ->where('starts_at', '<=', $from)
            ->where('ends_at', '>=', $to)
            ->exists();
    }

    public function coveredUntil(int $streamId): ?CarbonImmutable
    {
        $latest = CoverageInterval::query()->where('stream_id', $streamId)->max('ends_at');

        return $latest ? CarbonImmutable::parse($latest)->utc() : null;
    }

    /**
     * @return Collection<int, CoverageInterval>
     */
    public function intervals(int $streamId, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Collection
    {
        return CoverageInterval::query()
            ->where('stream_id', $streamId)
            ->when($from, fn ($q) => $q->where('ends_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('starts_at', '<=', $to))
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * @param  Collection<int, CoverageInterval>  $intervals
     */
    public static function coveredBy(Collection $intervals, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        foreach ($intervals as $interval) {
            if ($interval->starts_at <= $from && $interval->ends_at >= $to) {
                return true;
            }
        }

        return false;
    }
}
