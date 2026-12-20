<?php

namespace EuDrivingTime\Tests;

use EuDrivingTime\DriverState;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The simulator carries its tachograph state in a mutable array with two shapes (one for a
 * solo driver, one for a crew) and increments counters on it by name. A counter missing from
 * one shape is therefore not a typo the reader catches but a warning at runtime on whichever
 * path happens to reach it, so the shapes have to stay in step. They did not: `dailyRestCount`
 * was solo-only, while a crew reaches it through the ban-absorbed-into-rest path.
 */
class CrewStateCountersTest extends TestCase
{
    /**
     * Every counter the engine increments by name, and the shapes both have to carry.
     *
     * @return array<int, string>
     */
    private function counters(): array
    {
        return ['totalDrivenMin', 'breakCount', 'crewChangeCount', 'banWaitCount', 'dailyRestCount', 'totalRestMin', 'reducedRestCount', 'weekDriven', 'lastWeekDriven', 'weekStartTs'];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function assertCarriesEveryCounter(array $state, string $shape): void
    {
        foreach ($this->counters() as $counter) {
            $this->assertArrayHasKey($counter, $state, "The {$shape} state must carry {$counter}.");
        }
    }

    #[Test]
    public function a_resumed_crew_state_carries_every_counter_a_solo_one_does(): void
    {
        $solo = DriverState::resuming(driverCount: 1, blockRemainingMin: 200.0)->toEngineState();
        $crew = DriverState::resuming(driverCount: 2, blockRemainingMin: 200.0)->toEngineState();

        $this->assertCarriesEveryCounter($solo, 'solo');
        $this->assertCarriesEveryCounter($crew, 'crew');

        // Only the driving-window keys may differ: a solo driver has a daily allowance, a crew
        // has a 30h window. Everything else being identical is the invariant.
        $this->assertSame(['crewRemaining', 'crewProgramUntil'], array_values(array_diff(array_keys($crew), array_keys($solo))));
        $this->assertSame(['dailyRemaining', 'soloProgramUntil'], array_values(array_diff(array_keys($solo), array_keys($crew))));
    }

    #[Test]
    public function a_fresh_crew_state_carries_every_counter_a_solo_one_does(): void
    {
        $init = new ReflectionMethod(Simulator::class, 'initDriverState');

        $solo = $init->invoke(new Simulator(), 1, 270, 540);
        $crew = $init->invoke(new Simulator(), 2, 270, 540);

        $this->assertCarriesEveryCounter($solo, 'solo');
        $this->assertCarriesEveryCounter($crew, 'crew');

        $this->assertSame(['crewRemaining', 'crewProgramUntil'], array_values(array_diff(array_keys($crew), array_keys($solo))));
        $this->assertSame(['dailyRemaining', 'soloProgramUntil'], array_values(array_diff(array_keys($solo), array_keys($crew))));
        $this->assertSame(0, $crew['dailyRestCount']);
    }

    #[Test]
    public function a_resumed_crew_keeps_the_reduced_rests_it_has_already_taken(): void
    {
        // The counter decides whether the next daily rest may be a 9h one. Zeroing it for a
        // crew would hand back reductions the driver has already spent.
        $crew = DriverState::resuming(driverCount: 2, blockRemainingMin: 200.0, reducedRestCount: 2)->toEngineState();

        $this->assertSame(2, $crew['reducedRestCount']);
    }
}
