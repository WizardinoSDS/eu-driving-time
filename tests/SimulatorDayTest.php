<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A solo driver drives to the last minute of the day ({@see Simulator::simulateEta()}): the daily rest does not
 * come for the last 15 minutes, and a used-up day beats a used-up block.
 */
class SimulatorDayTest extends TestCase
{
    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
    }

    /**
     * One segment of `$minutes` minutes between two points in one country.
     *
     * @return list<RoutePoint>
     */
    private function singleSegment(int $minutes): array
    {
        return [
            new RoutePoint(1, 0.0, 'DE', 50.01, 9.01),
            new RoutePoint(2, (float) $minutes, 'DE', 50.02, 9.02),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return list<string>
     */
    private function types(array $itinerary): array
    {
        return array_map(fn (array $event): string => $event['type'], $itinerary);
    }

    #[Test]
    public function with_ten_minutes_of_the_day_left_after_the_block_the_break_comes_and_the_rest_is_driven(): void
    {
        $result = $this->sim->simulateEta(
            $this->singleSegment(300),
            1,
            Carbon::parse('2026-07-13 06:00:00'),
            [],
            1,
            270,
            280,
            2700,
            null,
        );

        $this->assertSame(
            ['drive', 'break_45min', 'drive', 'daily_rest', 'drive'],
            $this->types($result['itinerary'])
        );

        $itinerary = $result['itinerary'];
        $this->assertSame('2026-07-13 06:00', $itinerary[0]['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 10:30', $itinerary[0]['end']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 10:30', $itinerary[1]['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 11:15', $itinerary[1]['end']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 11:15', $itinerary[2]['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 11:25', $itinerary[2]['end']->format('Y-m-d H:i'));
        $this->assertSame(10.0, (float) $itinerary[2]['duration_min']);
        $this->assertSame('2026-07-13 11:25', $itinerary[3]['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 20:25', $itinerary[3]['end']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 20:25', $itinerary[4]['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 20:45', $itinerary[4]['end']->format('Y-m-d H:i'));

        $this->assertSame('2026-07-13 20:45', $result['eta']->format('Y-m-d H:i'));
        $this->assertSame(2, $result['stats']['break_count']);
    }

    #[Test]
    public function the_etd_is_the_mirror_of_it(): void
    {
        $result = $this->sim->simulateEtd(
            $this->singleSegment(300),
            Carbon::parse('2026-07-13 20:45:00'),
            [],
            1,
            270,
            280,
        );

        $this->assertSame('2026-07-13 06:00', $result['etd']->format('Y-m-d H:i'));
        $this->assertSame(
            ['drive', 'daily_rest', 'drive', 'break_45min', 'drive'],
            $this->types($result['itinerary'])
        );
    }

    #[Test]
    public function a_used_up_block_and_day_at_once_go_straight_to_the_rest(): void
    {
        $result = $this->sim->simulateEta(
            $this->singleSegment(300),
            1,
            Carbon::parse('2026-07-13 06:00:00'),
            [],
            1,
            270,
            270,
            2700,
            null,
        );

        $this->assertSame(['drive', 'daily_rest', 'drive'], $this->types($result['itinerary']));
        $this->assertSame(270.0, (float) $result['itinerary'][0]['duration_min']);
        $this->assertSame(30.0, (float) $result['itinerary'][2]['duration_min']);
    }
}
