<?php

namespace App\Feeds;

use App\Enums\DataSource;
use App\Enums\FeedEventType;
use App\Models\Round;
use App\Models\Stream;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Imports pasted round history (e.g. the multipliers shown in a game's history strip).
 *
 * The strip shows ORDER but no times, so the stream is marked order-only: rounds get evenly spaced
 * placeholder times purely to keep them in order, flagged as estimated, and every clock-based
 * experiment is skipped for this stream. Repeated pastes are de-duplicated by detecting the overlap
 * with the end of the existing history; a paste that does not connect is stored after a gap so no
 * rule is scored across it.
 */
class RoundHistoryImporter
{
    public const PLATFORM = 'import';

    public const SPACING_SECONDS = 10;

    public const MIN_OVERLAP = 3;

    public const MAX_VALUES = 2000;

    public function __construct(private FeedIngestor $ingestor) {}

    /**
     * Parse "9.72x 1.89x, 1.40x\n1.01x" into normalised two-decimal strings.
     *
     * @return array<int, string>
     */
    public static function parse(string $text): array
    {
        $tokens = preg_split('/[\s,;|]+/', trim(str_ireplace('x', ' ', $text)), -1, PREG_SPLIT_NO_EMPTY);
        $invalid = array_values(array_filter($tokens, fn ($t) => preg_match('/^\d{1,7}(\.\d{1,2})?$/', $t) !== 1 || ! Multiplier::isValid($t)));

        if ($invalid !== []) {
            throw new InvalidArgumentException('These values are not valid multipliers (1.00 or higher, up to two decimals): '.implode(', ', array_slice($invalid, 0, 5)).'.');
        }

        if ($tokens === []) {
            throw new InvalidArgumentException('No multipliers found. Paste values like: 9.72x 1.89x 1.40x');
        }

        if (count($tokens) > self::MAX_VALUES) {
            throw new InvalidArgumentException('Paste at most '.self::MAX_VALUES.' values at a time.');
        }

        return array_map(fn ($t) => Multiplier::normalize($t), $tokens);
    }

    /**
     * @return array{stream_id: int, room_label: string, parsed: int, overlap_skipped: int, added: int, gap_before: bool, total_rounds: int}
     */
    public function import(string $label, string $text, bool $newestFirst, bool $continuesPrevious): array
    {
        $values = self::parse($text);
        $chronological = $newestFirst ? array_reverse($values) : $values;

        $stream = Stream::resolve(self::PLATFORM, 'import-'.Str::slug($label), DataSource::Replay, $label);
        $stream->update(['order_only' => true, 'import_label' => $label, 'coverage_gap_seconds' => self::SPACING_SECONDS * 6]);

        $last = Round::query()->where('stream_id', $stream->id)->orderByDesc('provider_sequence')->first();
        $existing = $last === null ? [] : Round::query()
            ->where('stream_id', $stream->id)
            ->orderByDesc('provider_sequence')
            ->limit(self::MAX_VALUES)
            ->pluck('final_multiplier')
            ->map(fn ($m) => (string) $m)
            ->reverse()
            ->values()
            ->all();

        $overlap = $this->overlap($existing, $chronological);
        $new = array_slice($chronological, $overlap);
        $connected = $last === null || $overlap >= self::MIN_OVERLAP || $continuesPrevious;

        if ($new !== []) {
            $sequence = $last === null ? 1 : $last->provider_sequence + ($connected ? 1 : 2);
            $time = $last === null
                ? CarbonImmutable::now()->startOfSecond()->subSeconds(self::SPACING_SECONDS * count($new))
                : $last->provider_ended_at->addSeconds($connected ? self::SPACING_SECONDS : 3600);

            $firstSequence = $sequence;

            foreach ($new as $multiplier) {
                $this->ingestor->ingest(new NormalizedFeedEvent(
                    type: FeedEventType::RoundEnded,
                    platformKey: self::PLATFORM,
                    roomKey: $stream->room_key,
                    source: DataSource::Replay,
                    externalRoundId: 'imported-'.$sequence,
                    providerAt: $time,
                    multiplier: $multiplier,
                    sequence: $sequence,
                    receivedAt: $time,
                ), sync: true);

                $sequence++;
                $time = $time->addSeconds(self::SPACING_SECONDS);
            }

            Round::query()
                ->where('stream_id', $stream->id)
                ->whereBetween('provider_sequence', [$firstSequence, $sequence - 1])
                ->update(['time_estimated' => true]);
        }

        return [
            'stream_id' => $stream->id,
            'room_label' => $stream->room_label,
            'parsed' => count($values),
            'overlap_skipped' => $overlap,
            'added' => count($new),
            'gap_before' => $last !== null && $new !== [] && ! $connected,
            'total_rounds' => Round::query()->where('stream_id', $stream->id)->count(),
        ];
    }

    /**
     * Longest k such that the last k existing values equal the first k new values (k >= 3 to count,
     * or the whole paste when it is shorter than 3 and fully repeats the end of the history).
     *
     * @param  array<int, string>  $existing
     * @param  array<int, string>  $new
     */
    private function overlap(array $existing, array $new): int
    {
        $max = min(count($existing), count($new));

        for ($k = $max; $k >= 1; $k--) {
            if (array_slice($existing, -$k) === array_slice($new, 0, $k)) {
                return ($k >= self::MIN_OVERLAP || $k === count($new)) ? $k : 0;
            }
        }

        return 0;
    }
}
