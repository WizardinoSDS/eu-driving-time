<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SimulatorInputTest extends TestCase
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
    private function route(int $count, float $minutesEach, string $country, bool $withCoordinates = true): array
    {
        $points = [];

        for ($i = 0; $i < $count; $i++) {
            $points[] = new RoutePoint(
                $i,
                $i === 0 ? 0.0 : $minutesEach,
                $country,
                $withCoordinates ? 46.0 + $i * 0.01 : null,
                $withCoordinates ? 21.0 + $i * 0.01 : null,
            );
        }

        return $points;
    }

    #[Test]
    public function points_out_of_order_give_the_same_eta_as_ordered_points(): void
    {
        $ordered = $this->route(10, 60.0, 'RO');
        $shuffled = $ordered;
        mt_srand(42);
        shuffle($shuffled);
        $this->assertNotSame($ordered, $shuffled, 'The shuffle must actually reorder the points');

        $now = Carbon::parse('2026-07-08 08:00:00');

        $this->assertEquals(
            $this->simulator->simulateEta($ordered, 0, $now)['eta'],
            $this->simulator->simulateEta($shuffled, 0, $now)['eta'],
        );
        $this->assertEquals(
            $this->simulator->simulateEtd($ordered, $now)['etd'],
            $this->simulator->simulateEtd($shuffled, $now)['etd'],
        );
    }

    #[Test]
    public function lowercase_country_codes_still_hit_the_ban(): void
    {
        $departure = Carbon::parse('2026-07-04 20:00:00');
        $shortSundayBan = [
            'start' => Carbon::parse('2026-07-05 00:00:00'),
            'end' => Carbon::parse('2026-07-05 06:00:00'),
        ];

        $control = $this->simulator->simulateEta($this->route(11, 60.0, 'DE'), 0, $departure, ['FR' => [$shortSundayBan]]);
        $this->assertNotContains('ban_wait', array_column($control['itinerary'], 'type'), 'Control run: a ban in another country must not apply');

        $lowercasePoints = $this->simulator->simulateEta($this->route(11, 60.0, 'de'), 0, $departure, ['DE' => [$shortSundayBan]]);
        $lowercaseKey = $this->simulator->simulateEta($this->route(11, 60.0, 'DE'), 0, $departure, ['de' => [$shortSundayBan]]);

        foreach ([$lowercasePoints, $lowercaseKey] as $result) {
            $types = array_column($result['itinerary'], 'type');
            $this->assertContains('ban_wait', $types, 'The Sunday ban must be waited out. Itinerary: '.implode(', ', $types));
        }
    }

    #[Test]
    public function a_long_ban_under_lowercase_codes_is_absorbed_into_a_rest(): void
    {
        $departure = Carbon::parse('2026-07-04 20:00:00');
        $longSundayBan = [
            'start' => Carbon::parse('2026-07-05 00:00:00'),
            'end' => Carbon::parse('2026-07-05 22:00:00'),
        ];

        $lowercasePoints = $this->simulator->simulateEta($this->route(11, 60.0, 'de'), 0, $departure, ['DE' => [$longSundayBan]]);
        $lowercaseKey = $this->simulator->simulateEta($this->route(11, 60.0, 'DE'), 0, $departure, ['de' => [$longSundayBan]]);
        $expected = $this->simulator->simulateEta($this->route(11, 60.0, 'DE'), 0, $departure, ['DE' => [$longSundayBan]]);

        $this->assertContains('smart_daily_rest', array_column($expected['itinerary'], 'type'));
        $this->assertEquals($expected['eta'], $lowercasePoints['eta']);
        $this->assertEquals($expected['eta'], $lowercaseKey['eta']);
    }

    #[Test]
    public function points_without_coordinates_simulate_fine(): void
    {
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta($this->route(6, 60.0, 'RO', false), 0, $now);

        $this->assertEquals($now->copy()->addMinutes(300 + 45), $result['eta']);
        $this->assertNotEmpty($result['itinerary']);

        foreach ($result['itinerary'] as $event) {
            $coords = $event['coords'] ?? null;
            $this->assertNull($coords['lat'] ?? null);
            $this->assertNull($coords['lng'] ?? null);
        }
    }

    #[Test]
    public function a_point_without_coordinates_is_not_excluded_from_a_bounding_box_ban(): void
    {
        $departure = Carbon::parse('2026-07-04 20:00:00');
        $germanyBoxBan = [
            'start' => Carbon::parse('2026-07-05 00:00:00'),
            'end' => Carbon::parse('2026-07-05 06:00:00'),
            'bounding_box' => ['min_lat' => 47.0, 'max_lat' => 55.0, 'min_lng' => 6.0, 'max_lng' => 15.0],
        ];

        $withoutCoordinates = $this->simulator->simulateEta($this->route(11, 60.0, 'DE', false), 0, $departure, ['DE' => [$germanyBoxBan]]);
        $this->assertContains('ban_wait', array_column($withoutCoordinates['itinerary'], 'type'));

        $outsideTheBox = [];
        for ($i = 0; $i < 11; $i++) {
            $outsideTheBox[] = new RoutePoint($i, $i === 0 ? 0.0 : 60.0, 'DE', 40.0, 20.0);
        }
        $control = $this->simulator->simulateEta($outsideTheBox, 0, $departure, ['DE' => [$germanyBoxBan]]);
        $this->assertNotContains('ban_wait', array_column($control['itinerary'], 'type'), 'Control: a point known to lie outside the box is excluded');
    }

    #[Test]
    public function eta_and_etd_keep_the_input_timezone(): void
    {
        $now = Carbon::parse('2026-12-21 08:00', 'Europe/Bucharest');
        $route = $this->route(5, 60.0, 'RO');

        $this->assertSame('Europe/Bucharest', $this->simulator->simulateEta($route, 0, $now)['eta']->getTimezone()->getName());
        $this->assertSame('Europe/Bucharest', $this->simulator->simulateEtd($route, $now)['etd']->getTimezone()->getName());
    }

    #[Test]
    public function bans_given_in_another_timezone_do_not_change_the_result_timezone(): void
    {
        $now = Carbon::parse('2026-07-08 08:00', 'Europe/Bucharest');
        $ban = [
            'start' => Carbon::parse('2026-07-08 06:30', 'UTC'),
            'end' => Carbon::parse('2026-07-08 07:30', 'UTC'),
        ];

        $result = $this->simulator->simulateEta($this->route(5, 60.0, 'DE'), 0, $now, ['DE' => [$ban]]);

        $this->assertSame('Europe/Bucharest', $result['eta']->getTimezone()->getName());
        $this->assertNotEmpty(array_filter($result['itinerary'], fn ($e) => $e['type'] === 'ban_wait'));
    }

    #[Test]
    public function an_empty_route_returns_the_start_time(): void
    {
        $now = Carbon::parse('2026-12-21 08:00:00');

        $eta = $this->simulator->simulateEta([], 0, $now);
        $this->assertEquals($now, $eta['eta']);
        $this->assertSame([], $eta['itinerary']);

        $this->assertEquals($now, $this->simulator->simulateEtd([], $now)['etd']);

        $leg = $this->simulator->simulateLeg([], $now, DriverState::fresh(1));
        $this->assertEquals($now, $leg->arrival);
    }
}
