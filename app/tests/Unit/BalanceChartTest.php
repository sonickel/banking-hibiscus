<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Analysis\BalanceChart;
use App\Analysis\ChartSize;
use App\Analysis\CombinedChart;
use App\Analysis\FlowChart;
use App\Analysis\Scale;
use App\Analysis\Timeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BalanceChartTest extends TestCase
{
    private \DateTimeImmutable $today;
    private ChartSize $size;

    protected function setUp(): void
    {
        $this->today = self::d('2026-12-10');
        $this->size = ChartSize::all()[0];
    }

    private static function d(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day);
    }

    public function testCountsBackFromTodaysBalance(): void
    {
        $chart = new BalanceChart(500.0, ['2026-05-15' => 1000.0, '2026-11-20' => -700.0, '2026-12-05' => 200.0], $this->today);
        self::assertSame('2026-05-15', $chart->firstDay()->format('Y-m-d'));

        $c = $chart->build(new Timeline($chart->firstDay(), $this->today), $this->size);
        self::assertNotNull($c);
        self::assertSame([1000.0, 300.0, 500.0], array_slice(array_column($c['slots'], 'end'), -3));
        self::assertSame([1000.0, 300.0, 300.0], array_slice(array_column($c['slots'], 'low'), -3));
        self::assertSame(500.0, $c['end']);
        self::assertSame(500.0, $c['change']);
    }

    public function testPastPeriodEndsWithTheBalanceOfThatTime(): void
    {
        $chart = new BalanceChart(500.0, ['2026-05-15' => 1000.0, '2026-11-20' => -700.0, '2026-12-05' => 200.0], $this->today);
        $c = $chart->build(new Timeline(self::d('2026-11-01'), self::d('2026-11-30')), $this->size);
        self::assertNotNull($c);
        self::assertSame([300.0, '2026-11-30', -700.0], [$c['end'], $c['end_day'], $c['change']]);
        self::assertNull($chart->build(new Timeline(self::d('2027-01-01'), self::d('2027-01-31')), $this->size), 'Zukunft ist unbekannt');
    }

    public function testFutureBookingsDoNotShiftTheBalance(): void
    {
        $chart = new BalanceChart(100.0, ['2026-12-05' => 40.0, '2026-12-15' => -60.0], $this->today);
        $c = $chart->build(new Timeline(self::d('2026-12-01'), self::d('2026-12-31')), $this->size);
        self::assertNotNull($c);
        self::assertSame(['2026-12-05', '2026-12-10'], [$c['slots'][0]['from'], $c['end_day']]);
        self::assertSame(100.0, $c['end']);
    }

    public function testZeroIsAlwaysVisible(): void
    {
        foreach ([1000.0, -150000.0] as $balance) {
            $c = (new BalanceChart($balance, ['2026-11-20' => 1.0], $this->today))->build(new Timeline(self::d('2026-12-01'), $this->today), $this->size);
            self::assertContains(true, array_column($c['ticks'] ?? [], 'zero'));
        }
    }

    /** @return iterable<array{string, string, string, int}> */
    public static function periods(): iterable
    {
        yield 'Tag' => ['2026-12-10', '2026-12-10', 'day', 1];
        yield 'Monat' => ['2026-12-01', '2026-12-31', 'day', 31];
        yield 'Quartal' => ['2026-10-01', '2026-12-31', 'week', 14];
        yield 'Jahr' => ['2026-01-01', '2026-12-31', 'month', 12];
        yield 'angebrochene Monate' => ['2025-12-11', '2026-12-10', 'month', 13];
        yield 'zehn Jahre' => ['2017-01-01', '2026-12-31', 'quarter', 40];
    }

    #[DataProvider('periods')]
    public function testTimelineFitsThePeriod(string $from, string $to, string $unit, int $slots): void
    {
        $t = new Timeline(self::d($from), self::d($to));
        self::assertSame([$unit, $slots], [$t->unit, \count($t->slots)]);
        self::assertSame([$from, $to], [$t->slots[0]['from']->format('Y-m-d'), $t->slots[$slots - 1]['to']->format('Y-m-d')]);
        self::assertSame($t->days, array_sum(array_column($t->slots, 'days')));
    }

    public function testPeriodFromFilter(): void
    {
        $range = fn (?string $from, ?string $to) => null === ($t = Timeline::forPeriod($from ? self::d($from) : null, $to ? self::d($to) : null, self::d('2025-02-03'), null, $this->today))
            ? null : [$t->from->format('Y-m-d'), $t->to->format('Y-m-d')];
        self::assertSame(['2025-02-03', '2026-12-10'], $range(null, null));
        self::assertSame(['2026-12-01', '2026-12-31'], $range('2026-12-01', '2026-12-31'));
        self::assertSame(['2023-02-03', '2028-12-10'], $range('0001-01-01', '9999-12-31'));
        self::assertNull($range('2026-12-05', '2026-12-01'));
    }

    public function testFlowSumsPerSlot(): void
    {
        $time = new Timeline(self::d('2026-01-01'), self::d('2026-12-31'));
        $flow = FlowChart::build($time, $this->size, ['2026-12-01' => ['income' => 300.0, 'expense' => 0.0], '2026-12-31' => ['income' => 0.0, 'expense' => -100.0]]);
        self::assertNotNull($flow);
        self::assertSame([300.0, -100.0], [$flow['bars'][11]['income'], $flow['bars'][11]['expense']]);
        self::assertSame(0.0, $flow['bars'][10]['income']);
        self::assertNull(FlowChart::build($time, $this->size, []));
    }

    public function testCombinedChartUsesOneScale(): void
    {
        $chart = new BalanceChart(5000.0, ['2026-12-05' => -900.0], $this->today);
        $time = new Timeline(self::d('2026-12-01'), self::d('2026-12-31'));
        $both = CombinedChart::build($time, $this->size, $chart, ['2026-12-05' => ['income' => 0.0, 'expense' => -900.0]]);
        self::assertNotNull($both);
        self::assertSame($both['balance']['ticks'], $both['flow']['ticks']);
        self::assertSame(5000.0, $both['flow']['bars'][4]['balance']['end']);
        self::assertNull($both['flow']['bars'][20]['balance'], 'Zukunft');
        self::assertNull(CombinedChart::build($time, $this->size, $chart, []));
    }

    public function testNiceScale(): void
    {
        self::assertSame([-500.0, 0.0, 500.0, 1000.0, 1500.0, 2000.0], array_map(floatval(...), Scale::withZero([-120.0, 1800.0])['ticks']));
        self::assertSame([0.0, 1.0], array_map(floatval(...), Scale::withZero([0.0])['ticks']));
    }
}
