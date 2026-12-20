<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins how the simulator treats a clock that lands exactly on a ban edge, however coarse the route points are.
 */
class SimulatorBanBoundaryTest extends TestCase
{
    private Simulator $simulator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->simulator = new Simulator();
    }

    /**
     * @return array<string, list<array{start: Carbon, end: Carbon}>>
     */
    private function banFromEightToNine(): array
    {
        return ['DE' => [[
            'start' => Carbon::parse('2026-07-06 08:00'),
            'end' => Carbon::parse('2026-07-06 09:00'),
        ]]];
    }

    /**
     * @return list<RoutePoint>
     */
    private function evenRoute(int $pointCount, float $minutesPerSegment): array
    {
        $points = [];
        for ($i = 0; $i < $pointCount; $i++) {
            $points[] = new RoutePoint($i, $i === 0 ? 0.0 : $minutesPerSegment, 'DE');
        }

        return $points;
    }

    /**
     * @param  list<array<string, mixed>>  $itinerary
     * @return list<string>
     */
    private function describe(array $itinerary): array
    {
        return array_map(
            fn (array $event): string => $event['type'].' '.$event['start']->format('H:i').'-'.$event['end']->format('H:i'),
            $itinerary,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $itinerary
     * @return list<array<string, mixed>>
     */
    private function eventsOfType(array $itinerary, string $type): array
    {
        return array_values(array_filter($itinerary, fn (array $event): bool => $event['type'] === $type));
    }

    #[Test]
    public function a_long_segment_stops_at_the_ban_start(): void
    {
        $result = $this->simulator->simulateEta(
            $this->evenRoute(2, 300.0),
            0,
            Carbon::parse('2026-07-06 06:00'),
            $this->banFromEightToNine(),
        );

        $banWaits = $this->eventsOfType($result['itinerary'], 'ban_wait');
        $this->assertCount(1, $banWaits, implode(', ', $this->describe($result['itinerary'])));
        $this->assertSame('08:00', $banWaits[0]['start']->format('H:i'));
        $this->assertSame('09:00', $banWaits[0]['end']->format('H:i'));

        $drives = $this->eventsOfType($result['itinerary'], 'drive');
        $this->assertSame('06:00', $drives[0]['start']->format('H:i'));
        $this->assertSame('08:00', $drives[0]['end']->format('H:i'));

        // The 60 min ban wait resets the block like any stay of 45 minutes: 120 min before the ban, then
        // 180 min after it, no break: 09:00 + 180 = 12:00.
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'break_45min'));
        $this->assertSame('2026-07-06 12:00', $result['eta']->format('Y-m-d H:i'));
    }

    #[Test]
    public function dense_points_do_not_enter_the_ban(): void
    {
        $result = $this->simulator->simulateEta(
            $this->evenRoute(31, 10.0),
            0,
            Carbon::parse('2026-07-06 06:00'),
            $this->banFromEightToNine(),
        );

        $banWaits = $this->eventsOfType($result['itinerary'], 'ban_wait');
        $this->assertCount(1, $banWaits, implode(', ', $this->describe($result['itinerary'])));
        $this->assertSame('08:00', $banWaits[0]['start']->format('H:i'));
        $this->assertSame('09:00', $banWaits[0]['end']->format('H:i'));
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'break_45min'));
        $this->assertSame('2026-07-06 12:00', $result['eta']->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_leg_stops_at_the_ban_start_too(): void
    {
        $result = $this->simulator->simulateLeg(
            $this->evenRoute(2, 300.0),
            Carbon::parse('2026-07-06 06:00'),
            DriverState::fresh(1),
            $this->banFromEightToNine(),
        );

        $banWaits = $this->eventsOfType($result->itinerary, 'ban_wait');
        $this->assertCount(1, $banWaits);
        $this->assertSame('08:00', $banWaits[0]['start']->format('H:i'));
    }

    #[Test]
    public function arriving_exactly_at_the_ban_end_does_not_wait(): void
    {
        $result = $this->simulator->simulateEta(
            $this->evenRoute(2, 120.0),
            0,
            Carbon::parse('2026-07-06 09:00'),
            $this->banFromEightToNine(),
        );

        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'ban_wait'));
        $this->assertSame('2026-07-06 11:00', $result['eta']->format('Y-m-d H:i'));
    }

    #[Test]
    public function etd_waits_at_the_ban_end_when_walking_backwards(): void
    {
        $result = $this->simulator->simulateEtd(
            $this->evenRoute(2, 300.0),
            Carbon::parse('2026-07-06 11:00'),
            $this->banFromEightToNine(),
        );

        $banWaits = $this->eventsOfType($result['itinerary'], 'ban_wait');
        $this->assertCount(1, $banWaits, implode(', ', $this->describe($result['itinerary'])));
        $this->assertSame('08:00', $banWaits[0]['start']->format('H:i'));
        $this->assertSame('09:00', $banWaits[0]['end']->format('H:i'));

        $drives = $this->eventsOfType($result['itinerary'], 'drive');
        $this->assertSame('09:00', end($drives)['start']->format('H:i'));
    }

    #[Test]
    public function etd_with_dense_points_does_not_enter_the_ban(): void
    {
        $result = $this->simulator->simulateEtd(
            $this->evenRoute(31, 10.0),
            Carbon::parse('2026-07-06 11:00'),
            $this->banFromEightToNine(),
        );

        $banWaits = $this->eventsOfType($result['itinerary'], 'ban_wait');
        $this->assertCount(1, $banWaits, implode(', ', $this->describe($result['itinerary'])));
        $this->assertSame('08:00', $banWaits[0]['start']->format('H:i'));
        $this->assertSame('09:00', $banWaits[0]['end']->format('H:i'));
    }

    #[Test]
    public function etd_arriving_exactly_at_the_ban_start_does_not_wait(): void
    {
        $result = $this->simulator->simulateEtd(
            $this->evenRoute(2, 120.0),
            Carbon::parse('2026-07-06 08:00'),
            $this->banFromEightToNine(),
        );

        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'ban_wait'));
        $this->assertSame('2026-07-06 06:00', $result['etd']->format('Y-m-d H:i'));
    }

    /**
     * @return array<string, list<array{start: Carbon, end: Carbon}>>
     */
    private function banFromEightFor(int $minutes): array
    {
        $start = Carbon::parse('2026-07-06 08:00');

        return ['DE' => [['start' => $start, 'end' => $start->copy()->addMinutes($minutes)]]];
    }

    private function reducedRestsAfterBanOf(int $minutes): int
    {
        $result = $this->simulator->simulateLeg(
            $this->evenRoute(2, 300.0),
            Carbon::parse('2026-07-06 06:00'),
            DriverState::fresh(1),
            $this->banFromEightFor($minutes),
        );

        $this->assertNotEmpty($this->eventsOfType($result->itinerary, 'smart_daily_rest'), implode(', ', $this->describe($result->itinerary)));

        return $result->exitState->reducedRestCount;
    }

    #[Test]
    public function an_eleven_hour_ban_does_not_use_a_reduction(): void
    {
        $this->assertSame(0, $this->reducedRestsAfterBanOf(660));
    }

    #[Test]
    public function a_nine_hour_ban_counts_the_reduction(): void
    {
        $this->assertSame(1, $this->reducedRestsAfterBanOf(540));
    }

    #[Test]
    public function a_twenty_four_hour_ban_is_only_a_weekly_rest(): void
    {
        $result = $this->simulator->simulateEta(
            $this->evenRoute(2, 300.0),
            0,
            Carbon::parse('2026-07-06 06:00'),
            $this->banFromEightFor(1440),
        );

        $this->assertCount(1, $this->eventsOfType($result['itinerary'], 'weekly_rest'), implode(', ', $this->describe($result['itinerary'])));
        $this->assertSame(1, $result['stats']['weekly_rest_count']);
        $this->assertSame(0, $result['stats']['daily_rest_count']);
    }
}
