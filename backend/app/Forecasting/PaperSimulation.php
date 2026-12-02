<?php

namespace App\Forecasting;

use App\Models\Round;
use Carbon\CarbonImmutable;

/**
 * Read-only 1.20x paper simulation in virtual units. Nothing is wagered or sent anywhere.
 *
 * Documented rules (implementation assumptions; the screenshot itself was not available):
 *  - Every consecutive completed round is eligible; no rounds are skipped.
 *  - Each step stakes the full balance and cashes out at the target multiplier.
 *  - Win: balance × target, rounded DOWN to 0.01. Loss: balance becomes 0 and the sequence stops.
 *  - A round whose final displayed multiplier is exactly the target is ambiguous, so results are
 *    shown under both assumptions: "exact counts as win" and "exact counts as loss".
 *  - Windows are all fully observed runs of N consecutive rounds (overlapping, sliding by one).
 */
class PaperSimulation
{
    public function __construct(private CoverageService $coverage) {}

    /**
     * @return array<string, mixed>
     */
    public function run(int $streamId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $config = config('lab.simulation');
        $steps = (int) $config['steps'];

        $rounds = Round::query()
            ->where('stream_id', $streamId)
            ->closedInOrder()
            ->where('provider_ended_at', '>=', $from)
            ->where('provider_ended_at', '<=', $to)
            ->get(['id', 'provider_ended_at', 'final_multiplier', 'provider_sequence']);

        $intervals = $this->coverage->intervals($streamId, $from, $to);
        $flags = [0 => false];

        for ($i = 1; $i < $rounds->count(); $i++) {
            $flags[$i] = RoundHistory::contiguous($rounds[$i - 1], $rounds[$i], $intervals);
        }

        $windows = [];

        for ($start = 0; $start + $steps <= $rounds->count(); $start++) {
            for ($j = $start + 1; $j < $start + $steps; $j++) {
                if (! $flags[$j]) {
                    continue 2;
                }
            }

            $windows[] = $rounds->slice($start, $steps)->pluck('final_multiplier')->map(fn ($m) => (string) $m)->all();
        }

        return [
            'label' => 'Paper simulation — virtual units only, no wagers',
            'rules' => [
                'starting_balance' => $config['starting_balance'],
                'cashout_multiplier' => $config['cashout_multiplier'],
                'steps' => $steps,
                'stake' => 'Full balance every step',
                'rounding' => 'Round down to 0.01 after each win',
                'skip_rule' => 'None: every consecutive completed round is eligible',
                'windows' => 'All fully observed runs of consecutive rounds (overlapping)',
            ],
            'eligible_windows' => count($windows),
            'scenarios' => [
                'exact_counts_as_win' => $this->summarise($windows, $config, true),
                'exact_counts_as_loss' => $this->summarise($windows, $config, false),
            ],
        ];
    }

    /**
     * @param  array<int, string>  $multipliers
     * @param  array<string, mixed>  $config
     * @return array{balance: string, steps_completed: int, busted: bool}
     */
    public static function simulate(array $multipliers, array $config, bool $exactCountsAsWin): array
    {
        $balance = $config['starting_balance'];
        $target = $config['cashout_multiplier'];
        $completed = 0;

        foreach ($multipliers as $multiplier) {
            $comparison = bccomp($multiplier, $target, 2);
            $won = $comparison > 0 || ($comparison === 0 && $exactCountsAsWin);

            if (! $won) {
                return ['balance' => '0.00', 'steps_completed' => $completed, 'busted' => true];
            }

            $balance = bcmul($balance, $target, 2);
            $completed++;
        }

        return ['balance' => $balance, 'steps_completed' => $completed, 'busted' => false];
    }

    /**
     * @param  array<int, array<int, string>>  $windows
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function summarise(array $windows, array $config, bool $exactCountsAsWin): array
    {
        $results = array_map(fn ($w) => self::simulate($w, $config, $exactCountsAsWin), $windows);
        $distribution = collect($results)->countBy('balance')->sortKeys()->map(fn ($count, $balance) => ['ending_balance' => (string) $balance, 'windows' => $count])->values()->all();
        $stepsHistogram = collect($results)->where('busted', true)->countBy('steps_completed')->sortKeys()
            ->map(fn ($count, $steps) => ['wins_before_bust' => (int) $steps, 'windows' => $count])->values()->all();

        return [
            'completed_all_steps' => collect($results)->where('busted', false)->count(),
            'lost_full_balance' => collect($results)->where('busted', true)->count(),
            'ending_balance_distribution' => $distribution,
            'busted_after_steps' => $stepsHistogram,
            'mean_ending_balance' => $results === [] ? null : round(collect($results)->avg(fn ($r) => (float) $r['balance']), 2),
        ];
    }
}
