<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The order the bans come in does not change the itinerary, and a list that is already sorted is not sorted again.
 */
class SimulatorBansOrderTest extends TestCase
{
    private Simulator $simulator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->simulator = new Simulator();
    }

    /**
     * @return list<RoutePoint>
     */
    private function route(int $points = 300): array
    {
        $countries = ['DE', 'AT', 'IT'];
        $rows = [];
        for ($i = 0; $i < $points; $i++) {
            $rows[] = new RoutePoint($i + 1, $i === 0 ? 0.0 : 12.0, $countries[min(2, intdiv($i * 3, $points))], 46.0 + $i * 0.01, 9.0 + $i * 0.01);
        }

        return $rows;
    }

    /**
     * 20 bans per country, 7 h apart, lasting 2 to 9 h: some overlap, some touch.
     *
     * @return array<string, list<array{start: CarbonInterface, end: CarbonInterface}>>
     */
    private function sortedBans(): array
    {
        $origin = Carbon::parse('2026-07-13 06:00:00');
        $bans = [];
        foreach (['DE' => 0, 'AT' => 90, 'IT' => 210] as $country => $shiftMin) {
            for ($i = 0; $i < 20; $i++) {
                $start = $origin->copy()->addMinutes($shiftMin + $i * 420);
                $bans[$country][] = ['start' => $start, 'end' => $start->copy()->addHours(2 + ($i * 3) % 8)];
            }
        }

        return $bans;
    }

    /**
     * @param  array<string, list<array{start: CarbonInterface, end: CarbonInterface}>>  $bans
     * @return array<string, list<array{start: CarbonInterface, end: CarbonInterface}>>
     */
    private function shuffled(array $bans): array
    {
        return array_map(function (array $list): array {
            $out = [];
            foreach ($list as $i => $ban) {
                $i % 2 === 0 ? array_unshift($out, $ban) : $out[] = $ban;
            }

            return $out;
        }, $bans);
    }

    /**
     * @param  list<array<string, mixed>>  $itinerary
     * @return list<array{string, int, int}>
     */
    private function shape(array $itinerary): array
    {
        return array_map(fn (array $e): array => [$e['type'], $e['start']->timestamp, $e['end']->timestamp], $itinerary);
    }

    /**
     * @param  array<string, list<array{start: CarbonInterface, end: CarbonInterface}>>  $bans
     * @return array<string, mixed>
     */
    private function runAll(array $bans): array
    {
        $route = $this->route();
        $now = Carbon::parse('2026-07-13 06:00:00');
        $deadline = $now->copy()->addDays(6);

        $eta = $this->simulator->simulateEta($route, 1, $now, $bans, 2);
        $solo = $this->simulator->simulateEta($route, 1, $now, $bans, 1);
        $leg = $this->simulator->simulateLeg($route, $now, DriverState::resuming(1, 270.0, 540.0, null, 0, $deadline), $bans);
        $etd = $this->simulator->simulateEtd($route, $now->copy()->addDays(9), $bans, 1);

        return [
            'eta_crew' => [$this->shape($eta['itinerary']), $eta['eta']->timestamp],
            'eta_solo' => [$this->shape($solo['itinerary']), $solo['eta']->timestamp],
            'leg' => [$this->shape($leg->itinerary), $leg->arrival->timestamp, $leg->stats, $leg->exitState->toArray()],
            'etd' => [$this->shape($etd['itinerary']), $etd['etd']->timestamp],
        ];
    }

    #[Test]
    public function a_sorted_list_and_a_shuffled_one_give_the_same_itinerary(): void
    {
        $sorted = $this->sortedBans();
        $reversed = array_map('array_reverse', $sorted);

        $expected = $this->runAll($sorted);

        $this->assertNotEmpty($expected['leg'][0]);
        $this->assertSame($expected, $this->runAll($this->shuffled($sorted)));
        $this->assertSame($expected, $this->runAll($reversed));
    }

    #[Test]
    public function bans_with_the_same_start_keep_their_order(): void
    {
        $start = Carbon::parse('2026-07-13 08:00:00');
        $short = ['start' => $start, 'end' => $start->copy()->addHours(1), 'scope_type' => 'a'];
        $long = ['start' => $start->copy(), 'end' => $start->copy()->addHours(3), 'scope_type' => 'b'];
        $early = ['start' => $start->copy()->subHours(5), 'end' => $start->copy()->subHours(4), 'scope_type' => 'c'];

        $ordered = $this->precompute(['DE' => [$long, $short, $early]]);

        $this->assertSame(['c', 'b', 'a'], array_column($ordered['DE'], 'scope_type'));
        $this->assertSame([0, 1, 2], array_keys($ordered['DE']));
    }

    #[Test]
    public function a_list_that_is_already_sorted_is_not_sorted_again(): void
    {
        $countingStart = new class('2026-07-13 06:00:00') extends Carbon
        {
            public static int $timestampReads = 0;

            public function __get($name): mixed
            {
                if ($name === 'timestamp') {
                    self::$timestampReads++;
                }

                return parent::__get($name);
            }
        };
        $class = $countingStart::class;

        $bans = [];
        for ($i = 0; $i < 30; $i++) {
            $start = $class::parse('2026-07-13 06:00:00')->addHours($i * 5);
            $bans['DE'][] = ['start' => $start, 'end' => $start->copy()->addHours(2)];
        }

        $class::$timestampReads = 0;
        $this->precompute($bans);
        $sortedReads = $class::$timestampReads;

        $class::$timestampReads = 0;
        $this->precompute(['DE' => array_reverse($bans['DE'])]);
        $reversedReads = $class::$timestampReads;

        $this->assertSame(60, $sortedReads, 'One read per edge, nothing more for sorting.');
        $this->assertSame(60, $reversedReads, 'The reversed list is sorted on the integers already read, not on Carbon.');
    }

    #[Test]
    public function the_same_list_given_several_times_and_different_lists_do_not_get_mixed_up(): void
    {
        $route = $this->route(120);
        $now = Carbon::parse('2026-07-13 06:00:00');
        $deadline = $now->copy()->addDays(6);
        $first = $this->sortedBans();
        $second = [];
        foreach ($first as $country => $list) {
            $second[$country] = array_map(fn (array $ban): array => ['start' => $ban['start']->copy()->addHours(1), 'end' => $ban['end']->copy()->addHours(3)], $list);
        }

        $leg = fn (array $bans): array => $this->shape($this->simulator->simulateLeg(
            $route, $now, DriverState::resuming(1, 270.0, 540.0, null, 0, $deadline), $bans
        )->itinerary);

        $onFirst = $leg($first);
        $onSecond = $leg($second);

        $this->assertNotSame($onFirst, $onSecond);
        $this->assertSame($onFirst, $leg($first));
        $this->assertSame($onSecond, $leg($second));
        $this->assertSame($onFirst, $leg($first));
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $bans
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function precompute(array $bans): array
    {
        return (new ReflectionClass($this->simulator))->getMethod('precomputeBans')->invoke($this->simulator, $bans);
    }
}
