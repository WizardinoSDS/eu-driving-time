<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * {@see DriverState::afterStay()} follows the one rule the simulator applies at a planned stop
 * ({@see Simulator::restOfStay()}).
 */
class DriverStateAfterStayTest extends TestCase
{
    /**
     * Eleven points in one country, 30 minutes apart.
     *
     * @return list<RoutePoint>
     */
    private function route(): array
    {
        $rows = [];

        for ($i = 0; $i < 11; $i++) {
            $rows[] = new RoutePoint($i + 1, $i === 0 ? 0.0 : 30.0, 'DE', 50.0 + $i * 0.01, 9.0 + $i * 0.01);
        }

        return $rows;
    }

    #[Test]
    public function a_stay_under_45_minutes_changes_nothing(): void
    {
        $state = DriverState::resuming(1, 100.0, 100.0, reducedRestCount: 2);

        $this->assertSame($state, $state->afterStay(44));
    }

    #[Test]
    public function a_stay_of_45_minutes_refills_only_the_block(): void
    {
        $state = DriverState::resuming(1, 100.0, 100.0, reducedRestCount: 2, endedOnRest: false)->afterStay(45);

        $this->assertSame(270.0, $state->blockRemainingMin);
        $this->assertSame(100.0, $state->dailyRemainingMin);
        $this->assertSame(2, $state->reducedRestCount);
        $this->assertFalse($state->endedOnRest);
    }

    #[Test]
    public function a_stay_under_the_daily_rest_refills_the_block_and_counts_no_reduction(): void
    {
        $solo = DriverState::resuming(1, 100.0, 100.0, reducedRestCount: 2)->afterStay(539);
        $afterThree = DriverState::resuming(1, 100.0, 100.0, reducedRestCount: 3)->afterStay(659);
        $crew = DriverState::resuming(2, 100.0, null, 700.0)->afterStay(539);

        $this->assertSame(270.0, $solo->blockRemainingMin);
        $this->assertSame(100.0, $solo->dailyRemainingMin);
        $this->assertSame(2, $solo->reducedRestCount);
        $this->assertSame(270.0, $afterThree->blockRemainingMin);
        $this->assertSame(100.0, $afterThree->dailyRemainingMin);
        $this->assertSame(3, $afterThree->reducedRestCount);
        $this->assertSame(270.0, $crew->blockRemainingMin);
        $this->assertSame(700.0, $crew->crewRemainingMin);
    }

    #[Test]
    public function a_stay_of_sixty_minutes_midway_gives_the_same_arrival_as_the_simulator_with_the_stop_inside(): void
    {
        $rows = $this->route();
        $leg = function (int $from, int $to) use ($rows): array {
            $slice = array_values(array_filter($rows, fn (RoutePoint $row): bool => $row->sequence >= $from && $row->sequence <= $to));

            return array_map(
                fn (RoutePoint $row, int $i): RoutePoint => new RoutePoint($row->sequence, $i === 0 ? 0.0 : $row->minutesFromPrevious, $row->countryCode, $row->lat, $row->lng),
                $slice,
                array_keys($slice),
            );
        };

        $start = Carbon::parse('2026-07-13 06:00:00');
        $deadline = Carbon::parse('2026-07-19 06:00:00');
        $sim = new Simulator();

        $whole = $sim->simulateEta(
            $rows, 1, $start, [], 1, 150, 400, 2700, Carbon::parse('2026-07-13 06:00:00'), null,
            [['after_sequence' => 5, 'minutes' => 60, 'type' => 'unload', 'stop_id' => 7, 'stop_sequence' => 1]],
        );

        $first = $sim->simulateLeg($leg(1, 5), $start, DriverState::resuming(1, 150.0, 400.0, weeklyDeadline: $deadline));
        $second = $sim->simulateLeg(
            $leg(5, 11),
            Carbon::instance($first->arrival)->addMinutes(60),
            $first->exitState->afterStay(60),
        );

        $this->assertSame([], array_filter($whole['itinerary'], fn (array $event): bool => $event['type'] === 'break_45min'));
        $this->assertSame($whole['eta']->getTimestamp(), $second->arrival->getTimestamp());
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    public static function staysByDriver(): array
    {
        $cases = [];

        foreach ([1, 2] as $driverCount) {
            foreach ([0, 1, 2, 3] as $reducedRests) {
                foreach ([44, 45, 539, 540, 659, 660, 2699, 2700] as $stayMin) {
                    $cases[sprintf('%s, %d reductions, %d min', $driverCount === 1 ? 'solo' : 'crew', $reducedRests, $stayMin)] = [$driverCount, $reducedRests, $stayMin];
                }
            }
        }

        return $cases;
    }

    /**
     * The stop inside the simulator and {@see DriverState::afterStay()} follow one rule: the same number of reductions
     * and the same refilled day or not. The refilled day shows in what is left of it after 180 minutes driven past the stop.
     *
     * The solo program of 13 / 15 h ({@see Simulator::soloProgramFor()}) is taken out of the calculation: after three
     * reductions it cuts the driving past the stop and puts a rest that would wrongly read as the effect of the stop,
     * and only the stop is measured here.
     */
    #[Test]
    #[DataProvider('staysByDriver')]
    public function the_simulator_and_after_stay_count_a_stop_the_same_way(int $driverCount, int $reducedRests, int $stayMin): void
    {
        $sim = new Simulator();
        $engine = new ReflectionClass(Simulator::class);
        $state = $engine->getMethod('initDriverState')->invoke($sim, $driverCount);
        $state['reducedRestCount'] = $reducedRests;

        if ($driverCount === 1) {
            $state['soloProgramUntil'] = Carbon::parse('2100-01-01 00:00:00')->getTimestamp();
        }

        $result = $engine->getMethod('runForward')->invoke(
            $sim, $this->route(), Carbon::parse('2026-07-13 06:00:00'), [], $state, Carbon::parse('2026-07-20 06:00:00'),
            2700, $driverCount, [], false,
            [['after_sequence' => 5, 'minutes' => $stayMin, 'type' => 'unload', 'stop_id' => 7, 'stop_sequence' => 1]],
        );

        $fresh = $driverCount === 1 ? 540.0 : (float) Simulator::CREW_MAX_DRIVING_MIN;
        $drivenBefore = 120.0;
        $drivenAfter = 180.0;
        $engineRested = $driverCount === 1
            ? $result['state']['dailyRemaining'] > $fresh - $drivenBefore - $drivenAfter
            : $result['state']['crewRemaining'] > $fresh - $drivenBefore - $drivenAfter;

        $start = $driverCount === 1
            ? DriverState::resuming(1, 100.0, 100.0, reducedRestCount: $reducedRests)
            : DriverState::resuming(2, 100.0, null, 100.0, reducedRestCount: $reducedRests);
        $after = $start->afterStay($stayMin);
        $afterRested = $driverCount === 1 ? $after->dailyRemainingMin === $fresh : $after->crewRemainingMin === $fresh;

        $this->assertSame($result['state']['reducedRestCount'], $after->reducedRestCount);
        $this->assertSame($engineRested, $afterRested);
    }
}
