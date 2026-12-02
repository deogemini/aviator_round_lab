<?php

namespace Tests\Unit;

use App\Forecasting\PaperSimulation;
use PHPUnit\Framework\TestCase;

class PaperSimulationTest extends TestCase
{
    private array $config = ['starting_balance' => '100.00', 'cashout_multiplier' => '1.20', 'steps' => 20];

    public function test_all_wins_compound_with_round_down_each_step(): void
    {
        $result = PaperSimulation::simulate(array_fill(0, 20, '2.00'), $this->config, true);

        $this->assertFalse($result['busted']);
        $this->assertSame(20, $result['steps_completed']);
        $this->assertSame('3833.44', $result['balance']);
    }

    public function test_round_down_rule_is_applied(): void
    {
        $result = PaperSimulation::simulate(['5.00', '5.00', '5.00'], ['starting_balance' => '100.00', 'cashout_multiplier' => '1.20', 'steps' => 3], true);

        // 100 → 120 → 144 → 172.80
        $this->assertSame('172.80', $result['balance']);

        $result = PaperSimulation::simulate(['5.00'], ['starting_balance' => '0.05', 'cashout_multiplier' => '1.20', 'steps' => 1], true);
        $this->assertSame('0.06', $result['balance']);
    }

    public function test_a_loss_busts_the_full_balance(): void
    {
        $result = PaperSimulation::simulate(['2.00', '1.19', '3.00'], $this->config, true);

        $this->assertTrue($result['busted']);
        $this->assertSame(1, $result['steps_completed']);
        $this->assertSame('0.00', $result['balance']);
    }

    public function test_exact_cashout_boundary_differs_by_assumption(): void
    {
        $win = PaperSimulation::simulate(['1.20'], $this->config, true);
        $loss = PaperSimulation::simulate(['1.20'], $this->config, false);

        $this->assertFalse($win['busted']);
        $this->assertSame('120.00', $win['balance']);
        $this->assertTrue($loss['busted']);
    }
}
