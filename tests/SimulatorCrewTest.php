<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The crew's driving cap: 18h in its window, and the backward walk (ETD) agreeing with the forward one (ETA).
 */
class SimulatorCrewTest extends TestCase
{
    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
    }

    /**
     * One country, one minute per point: `$minutes` minutes of driving.
     *
     * @return list<RoutePoint>
     */
    private function makeBreakdown(int $minutes): array
    {
        $rows = [];

        for ($i = 0; $i <= $minutes; $i++) {
            $rows[] = new RoutePoint($i, $i === 0 ? 0.0 : 1.0, 'DE', 50.0 + ($i * 0.001), 9.0 + ($i * 0.001));
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function eventCount(array $itinerary, string $type): int
    {
        return count(array_filter($itinerary, fn (array $event): bool => $event['type'] === $type));
    }

    #[Test]
    public function the_crew_drives_at_most_18_hours_in_its_window(): void
    {
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(1200),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 06:00:00'),
            bansByCountry: [],
            driverCount: 2,
        );

        $itinerary = $result['itinerary'];
        $restAt = null;
        $drivenBefore = 0.0;
        $crewChanges = 0;

        foreach ($itinerary as $position => $event) {
            if ($event['type'] === 'crew_rest') {
                $restAt = $position;
                break;
            }

            $drivenBefore += $event['type'] === 'drive' ? $event['duration_min'] : 0.0;
            $crewChanges += $event['type'] === 'crew_change' ? 1 : 0;
        }

        $this->assertNotNull($restAt);
        $this->assertSame(540, $itinerary[$restAt]['duration_min']);
        $this->assertEqualsWithDelta(1080, $drivenBefore, 0.01);
        $this->assertSame(3, $crewChanges);
        $this->assertSame('2026-07-14 00:15', $itinerary[$restAt]['start']->format('Y-m-d H:i'));
        $this->assertEqualsWithDelta(1200, $result['stats']['total_driving_min'], 0.01);
        $this->assertSame('2026-07-14 11:15', $result['eta']->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_fresh_crew_state_has_1080(): void
    {
        $this->assertSame(1080, Simulator::CREW_MAX_DRIVING_MIN);
        $this->assertSame(1080.0, DriverState::fresh(2)->crewRemainingMin);
        $this->assertSame(1080.0, DriverState::resuming(2, 270.0)->crewRemainingMin);
        $this->assertSame(1080.0, DriverState::fresh(2)->cappedToNormal()->crewRemainingMin);
    }

    /**
     * A 10 h ban absorbed into a rest in the ETD starts the crew's 21 h program over: what is driven before it no
     * longer counts against the program after it. The program used to run through the rest, and the ETD put a second
     * rest, extra, right in front of the one in the ban (the departure came out 9 h earlier).
     */
    #[Test]
    public function the_etd_restarts_the_crew_program_after_a_ban_absorbed_into_a_rest(): void
    {
        $arrival = Carbon::parse('2026-03-02 22:00', 'Europe/Berlin');
        $banEnd = $arrival->copy()->subMinutes(300);
        $bans = ['DE' => [['start' => $banEnd->copy()->subHours(10), 'end' => $banEnd]]];
        $route = [
            new RoutePoint(1, 0.0, 'DE', 50.0, 10.0),
            new RoutePoint(2, 600.0, 'DE', 50.1, 10.1),
            new RoutePoint(3, 300.0, 'DE', 50.2, 10.2),
        ];

        $result = $this->sim->simulateEtd($route, $arrival, $bans, 2);

        $types = array_map(fn (array $event): string => $event['type'], $result['itinerary']);

        $this->assertNotContains('crew_rest', $types);
        $this->assertSame(1, count(array_filter($types, fn (string $type): bool => $type === 'smart_daily_rest')));
        $this->assertSame('2026-03-01 20:45', $result['etd']->format('Y-m-d H:i'));
    }

    /**
     * With the cap of 1080 = 4 x 270 the crew's day ends together with a block: the ETD used to put a 5 minute driver
     * swap in front of the rest, which the ETA does not, and the departure came out 5 minutes too early.
     */
    #[Test]
    public function the_etd_puts_the_crew_rest_before_the_swap_like_the_eta(): void
    {
        $start = Carbon::parse('2026-07-14 06:00:00');
        $breakdown = $this->makeBreakdown(1080);

        $eta = $this->sim->simulateEta($breakdown, 0, $start, [], 2);
        $etd = $this->sim->simulateEtd($breakdown, $eta['eta'], [], 2);

        $this->assertSame($start->format('Y-m-d H:i'), $etd['etd']->format('Y-m-d H:i'));
        $this->assertSame($this->eventCount($eta['itinerary'], 'crew_change'), $this->eventCount($etd['itinerary'], 'crew_change'));
        $this->assertSame($this->eventCount($eta['itinerary'], 'crew_rest'), $this->eventCount($etd['itinerary'], 'crew_rest'));
    }

    #[Test]
    public function the_etd_puts_no_swap_right_before_the_rest(): void
    {
        $start = Carbon::parse('2026-07-14 06:00:00');
        $breakdown = $this->makeBreakdown(1081);

        $eta = $this->sim->simulateEta($breakdown, 0, $start, [], 2);
        $etd = $this->sim->simulateEtd($breakdown, $eta['eta'], [], 2);

        $types = array_map(fn (array $event): string => $event['type'], $etd['itinerary']);
        $rest = array_search('crew_rest', $types, true);

        $this->assertNotFalse($rest);
        $this->assertNotSame('crew_change', $types[$rest - 1] ?? null);
        $this->assertNotSame('crew_change', $types[$rest + 1] ?? null);
        $this->assertSame($start->format('Y-m-d H:i'), $etd['etd']->format('Y-m-d H:i'));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function crewRouteMinutes(): array
    {
        return [
            '1080' => [1080],
            '1081' => [1081],
            '1350' => [1350],
            '1620' => [1620],
            '2160' => [2160],
            '2200' => [2200],
            '3240' => [3240],
        ];
    }

    #[Test]
    #[DataProvider('crewRouteMinutes')]
    public function the_etd_gives_back_the_departure_the_eta_computed(int $minutes): void
    {
        $start = Carbon::parse('2026-07-14 06:00:00');
        $breakdown = $this->makeBreakdown($minutes);

        $eta = $this->sim->simulateEta($breakdown, 0, $start, [], 2);
        $etd = $this->sim->simulateEtd($breakdown, $eta['eta'], [], 2);

        $this->assertSame($start->format('Y-m-d H:i'), $etd['etd']->format('Y-m-d H:i'));
    }
}
