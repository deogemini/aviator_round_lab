<?php

namespace Tests\Feature;

use App\Enums\ForecastState;
use App\Feeds\RoundHistoryImporter;
use App\Models\EventTimeForecast;
use App\Models\Forecast;
use App\Models\NextRoundEstimate;
use App\Models\Round;
use App\Models\Stream;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\LabTestCase;

class ImportRoundsTest extends LabTestCase
{
    /**
     * The 24 SportPesa rounds from the user's screenshots, as the strip shows them (newest first).
     */
    private const STRIP = '9.72x 1.89x 1.40x 1.01x 1.00x 1.29x 6.15x 1.19x 1.66x 12.41x 2.26x 8.72x 1.08x 5.30x 2.73x 1.07x 8.06x 4.48x 1.83x 63.76x 5.12x 2.07x 3.34x 1.21x';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function import(string $text, array $extra = [])
    {
        return $this->postJson('/api/v1/imports/rounds', $extra + ['label' => 'SportPesa Aviator', 'text' => $text, 'order' => 'newest_first']);
    }

    private function sequence(): array
    {
        return Round::query()->orderBy('provider_sequence')->pluck('final_multiplier')->map(fn ($m) => (string) $m)->all();
    }

    public function test_parses_the_history_strip_into_chronological_rounds(): void
    {
        $response = $this->import(self::STRIP)->assertCreated();

        $response->assertJsonPath('data.parsed', 24)->assertJsonPath('data.added', 24)->assertJsonPath('data.overlap_skipped', 0);
        $sequence = $this->sequence();
        $this->assertSame('1.21', $sequence[0]);
        $this->assertSame('9.72', $sequence[23]);
        $this->assertSame('63.76', $sequence[4]);

        $stream = Stream::query()->sole();
        $this->assertTrue($stream->order_only);
        $this->assertSame('replay', $stream->source->value);
        $this->assertTrue(Round::query()->where('time_estimated', false)->doesntExist());
        $this->assertTrue(Round::query()->whereNotNull('duration_ms')->doesntExist());
    }

    public function test_oldest_first_order_and_flexible_separators(): void
    {
        $this->import("1.21x, 3.34x\n2.07X;5.12", ['order' => 'oldest_first'])->assertCreated();

        $this->assertSame(['1.21', '3.34', '2.07', '5.12'], $this->sequence());
    }

    public function test_invalid_values_are_rejected_without_importing_anything(): void
    {
        $this->import('1.21x 0.50x abc 3.33x')->assertStatus(422)->assertJsonValidationErrors('text');
        $this->import('')->assertStatus(422);
        $this->postJson('/api/v1/imports/rounds', ['label' => 'x', 'text' => '1.2', 'order' => 'sideways'])->assertStatus(422)->assertJsonValidationErrors(['label', 'order']);

        $this->assertSame(0, Round::query()->count());
    }

    public function test_overlapping_pastes_are_deduplicated(): void
    {
        $this->import('1.66x 12.41x 2.26x 8.72x 1.08x')->assertCreated();
        // Later paste: three new rounds, then the same five as before.
        $this->import('6.15x 1.29x 1.19x 1.66x 12.41x 2.26x 8.72x 1.08x')
            ->assertCreated()
            ->assertJsonPath('data.overlap_skipped', 5)
            ->assertJsonPath('data.added', 3)
            ->assertJsonPath('data.gap_before', false);

        $this->assertSame(['1.08', '8.72', '2.26', '12.41', '1.66', '1.19', '1.29', '6.15'], $this->sequence());

        // The strip always starts with the newest rounds; re-pasting them adds nothing.
        $this->import('6.15x 1.29x 1.19x')->assertCreated()->assertJsonPath('data.added', 0);
        $this->assertCount(8, $this->sequence());
    }

    public function test_unconnected_paste_is_stored_after_a_gap(): void
    {
        $this->import('2.10x 2.20x 2.30x')->assertCreated();
        $this->import('3.10x 3.20x')->assertCreated()->assertJsonPath('data.gap_before', true);

        $rounds = Round::query()->orderBy('provider_sequence')->get();
        $this->assertSame(1, $rounds[3]->provider_sequence - $rounds[2]->provider_sequence - 1, 'Sequence jumps across the gap');
        $this->assertGreaterThan(60, $rounds[2]->provider_ended_at->diffInSeconds($rounds[3]->provider_ended_at));
    }

    public function test_paste_marked_as_continuing_is_joined_without_a_gap(): void
    {
        $this->import('2.10x 2.20x 2.30x')->assertCreated();
        $this->import('3.10x 3.20x', ['continues_previous' => true])->assertCreated()->assertJsonPath('data.gap_before', false);

        $sequences = Round::query()->orderBy('provider_sequence')->pluck('provider_sequence')->all();
        $this->assertSame(range($sequences[0], $sequences[0] + 4), $sequences);
    }

    public function test_only_order_based_experiments_run_on_imported_history(): void
    {
        $this->import(self::STRIP)->assertCreated();

        $codes = Forecast::query()->pluck('rule_code')->unique()->values()->all();
        foreach ($codes as $code) {
            $this->assertStringNotContainsString('A_', substr($code, 0, 2));
            $this->assertStringStartsNotWith('H_', $code);
            $this->assertNotSame('B_11X', $code);
        }

        $this->assertSame(0, EventTimeForecast::query()->count());
        $this->assertGreaterThan(0, Forecast::query()->where('rule_code', 'C_BLUE_INDICATORS')->count(), '1.29x, 1.00x and 1.07x… include listed indicators');
    }

    public function test_range_forecasts_bind_by_order_and_are_scored(): void
    {
        $this->import(self::STRIP)->assertCreated();

        $scored = NextRoundEstimate::query()->where('state', 'scored')->count();
        $this->assertSame(23, $scored, 'Every round after the first is scored against the estimate saved before it');
        $this->assertSame(0, NextRoundEstimate::query()->whereNotNull('actual_ms')->count(), 'No durations: timing is never scored');
    }

    public function test_rule_c_on_the_real_strip(): void
    {
        $this->import(self::STRIP)->assertCreated();

        // 1.29x is followed by 1.00, 1.01, 1.40, 1.89, 9.72 — no 50x within five rounds.
        $forecast = Forecast::query()->where('rule_code', 'C_BLUE_INDICATORS')->where('variant', 'indicator 1.29x')->sole();
        $this->assertSame(ForecastState::Miss, $forecast->state);
    }

    public function test_results_mark_clock_rules_not_applicable(): void
    {
        $this->import(self::STRIP)->assertCreated();
        $stream = Stream::query()->sole();

        $report = $this->getJson("/api/v1/streams/{$stream->id}/performance")->assertOk();
        $rules = collect($report->json('rules'))->keyBy('code');

        $this->assertTrue($report->json('order_only'));
        $this->assertStringContainsString('not applicable', strtolower($rules['A_PINK']['not_applicable']));
        $this->assertNull($rules['C_BLUE_INDICATORS']['not_applicable']);
        $this->assertNotNull($rules['C_BLUE_INDICATORS']['variants'][0]['baseline_rate']);
        $this->assertSame('Not applicable (imported history has no round times)', $report->json('event_timing.status'));
        $this->assertSame('Insufficient data', $report->json('range.status'), 'The range model needs 50 earlier rounds');
    }

    public function test_imported_history_appears_as_a_selectable_room(): void
    {
        $this->import(self::STRIP)->assertCreated();

        $import = collect($this->getJson('/api/v1/platforms')->json('data'))->firstWhere('key', 'import');
        $this->assertSame('Imported history', $import['name']);
        $this->assertSame('SportPesa Aviator', $import['rooms'][0]['room_label']);
        $this->assertTrue($import['rooms'][0]['order_only']);

        $stream = Stream::query()->where('order_only', true)->sole();
        $this->getJson("/api/v1/streams/{$stream->id}/rounds")->assertJsonPath('data.0.time_estimated', true);
    }

    public function test_only_admins_can_import(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->import(self::STRIP)->assertForbidden();
        $this->assertSame(0, Round::query()->count());
    }

    public function test_parser_unit(): void
    {
        $this->assertSame(['9.72', '1.00', '10.00'], RoundHistoryImporter::parse(' 9.72x 1x  10.0X '));
    }
}
