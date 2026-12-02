<?php

namespace App\Forecasting;

use App\Models\CoverageInterval;
use App\Models\Round;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The rounds a rule is allowed to see when it issues a forecast: closed rounds from the same stream
 * that ended no later than the trigger round AND had already arrived by the issue time.
 * Rounds from the future are never loaded, even if they already exist in the database.
 */
final class RoundHistory
{
    /**
     * @param  Collection<int, Round>  $rounds  ascending, last element is the trigger round
     * @param  Collection<int, CoverageInterval>  $intervals
     */
    private function __construct(private Collection $rounds, private Collection $intervals) {}

    public static function upTo(Round $trigger, CarbonImmutable $issuedAt, int $limit = 400): self
    {
        $rounds = Round::query()
            ->where('stream_id', $trigger->stream_id)
            ->closedInOrder()
            ->where('provider_ended_at', '<=', $trigger->provider_ended_at)
            ->where('received_ended_at', '<=', $issuedAt)
            ->reorder()
            ->orderByDesc('provider_ended_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        $intervals = $rounds->isEmpty()
            ? collect()
            : app(CoverageService::class)->intervals($trigger->stream_id, $rounds->first()->provider_ended_at, $trigger->provider_ended_at);

        return new self($rounds, $intervals);
    }

    /**
     * @return Collection<int, Round>
     */
    public function rounds(): Collection
    {
        return $this->rounds;
    }

    public function trigger(): ?Round
    {
        return $this->rounds->last();
    }

    /**
     * The longest run of consecutive rounds ending at the trigger with no feed gap between them.
     *
     * @return Collection<int, Round>
     */
    public function contiguousTail(): Collection
    {
        $tail = [];
        $next = null;

        foreach ($this->rounds->reverse() as $round) {
            if ($next !== null && ! self::contiguous($round, $next, $this->intervals)) {
                break;
            }

            $tail[] = $round;
            $next = $round;
        }

        return collect(array_reverse($tail));
    }

    /**
     * $flags[$i] is true when rounds[$i-1] → rounds[$i] has no feed gap.
     *
     * @return array<int, bool>
     */
    public function contiguityFlags(): array
    {
        $flags = [0 => false];

        for ($i = 1; $i < $this->rounds->count(); $i++) {
            $flags[$i] = self::contiguous($this->rounds[$i - 1], $this->rounds[$i], $this->intervals);
        }

        return $flags;
    }

    /**
     * Length of the run of rounds satisfying $predicate that ends at the trigger, or null when the
     * run reaches back to a feed gap (its true length is then unknown).
     */
    public function runLengthAtEnd(callable $predicate, ?Collection $tail = null): ?int
    {
        $tail ??= $this->contiguousTail();
        $length = 0;

        foreach ($tail->reverse() as $round) {
            if (! $predicate($round)) {
                return $length;
            }

            $length++;
        }

        return null;
    }

    /**
     * @param  Collection<int, CoverageInterval>  $intervals
     */
    public static function contiguous(Round $earlier, Round $later, Collection $intervals): bool
    {
        if ($earlier->provider_sequence !== null && $later->provider_sequence !== null && $later->provider_sequence !== $earlier->provider_sequence + 1) {
            return false;
        }

        return CoverageService::coveredBy($intervals, $earlier->provider_ended_at, $later->provider_ended_at);
    }
}
