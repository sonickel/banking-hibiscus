<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Analysis\BalanceChart;
use App\Analysis\FlowChart;
use App\Analysis\Scale;
use PHPUnit\Framework\TestCase;

final class BalanceChartTest extends TestCase
{
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->today = new \DateTimeImmutable('2026-12-10');
    }

    public function testCountsBackFromTodaysBalance(): void
    {
        $chart = new BalanceChart(500.0, ['2026-10-15' => 1000.0, '2026-11-20' => -700.0, '2026-12-05' => 200.0], $this->today);
        self::assertSame('2026-10-15', $chart->firstDay()->format('Y-m-d'));

        $c = $chart->build(FlowChart::monthSlots($chart->firstDay(), $this->today));
        self::assertNotNull($c);
        self::assertSame([1000.0, 300.0, 500.0], array_column($c['slots'], 'end'));
        self::assertSame([1000.0, 300.0, 300.0], array_column($c['slots'], 'low'));
        self::assertSame(500.0, $c['current']);
        self::assertSame(-500.0, $c['change']);
        self::assertSame('2026-10-15', $c['since']->format('Y-m-d'));
    }

    public function testFutureBookingsDoNotShiftTheBalance(): void
    {
        $chart = new BalanceChart(100.0, ['2026-12-05' => 40.0, '2026-12-15' => -60.0], $this->today);
        $c = $chart->build(FlowChart::daySlots($this->today));
        self::assertNotNull($c);
        self::assertSame(100.0, $c['current']);
        self::assertNull($c['slots'][0]['end'], 'vor der ersten Buchung ist der Stand unbekannt');
        self::assertSame(100.0, $c['slots'][24]['end']);
    }

    public function testZeroLineOnlyWhenNearby(): void
    {
        $zero = static fn (?array $c) => \in_array(true, array_column($c['ticks'] ?? [], 'zero'), true);
        $slots = FlowChart::daySlots($this->today);
        self::assertTrue($zero((new BalanceChart(1000.0, ['2026-12-01' => 800.0, '2026-11-20' => 1.0], $this->today))->build($slots)));
        $loan = (new BalanceChart(-150000.0, ['2026-12-01' => 650.0, '2026-11-20' => 650.0], $this->today))->build($slots);
        self::assertFalse($zero($loan));
        self::assertNull($loan['area'] ?? null);
    }

    public function testMonthSlotsAreCappedAndSharedWithFlow(): void
    {
        $slots = FlowChart::monthSlots(new \DateTimeImmutable('2020-05-17'), $this->today);
        self::assertCount(36, $slots);
        self::assertSame('2024-01', $slots[0]['key']);
        $flow = FlowChart::build($slots, ['2026-12' => ['income' => 300.0, 'expense' => -100.0]], new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'));
        self::assertNotNull($flow);
        self::assertSame(300.0, $flow['income']);
        self::assertTrue($flow['bars'][35]['sel']);
        self::assertFalse($flow['bars'][34]['sel']);
        self::assertNull(FlowChart::build($slots, []));
    }

    public function testNiceScale(): void
    {
        self::assertSame([-500.0, 0.0, 500.0, 1000.0, 1500.0, 2000.0], array_map(floatval(...), Scale::nice(-120, 1800)['ticks']));
        self::assertSame(['min' => 4.0, 'max' => 6.0], array_intersect_key(Scale::nice(5, 5), ['min' => 1, 'max' => 1]));
    }
}
