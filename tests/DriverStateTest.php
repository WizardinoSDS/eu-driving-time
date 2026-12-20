<?php

namespace EuDrivingTime\Tests;

use EuDrivingTime\DriverState;
use PHPUnit\Framework\TestCase;

final class DriverStateTest extends TestCase
{
    public function test_a_fresh_solo_driver_has_a_full_block_and_day(): void
    {
        $s = DriverState::fresh(1);
        $this->assertSame(1, $s->driverCount);
        $this->assertEquals(270.0, $s->blockRemainingMin);
        $this->assertEquals(540.0, $s->dailyRemainingMin);
    }

    public function test_state_survives_an_array_round_trip(): void
    {
        $s = DriverState::fresh(2);
        $this->assertSame($s->fingerprint(), DriverState::fromArray($s->toArray())->fingerprint());
    }

    public function test_a_stay_of_nine_hours_gives_a_reduced_rest_and_counts_it(): void
    {
        $s = DriverState::resuming(1, 60.0, 100.0)->afterStay(540);
        $this->assertEquals(270.0, $s->blockRemainingMin);
        $this->assertEquals(540.0, $s->dailyRemainingMin);
        $this->assertSame(1, $s->reducedRestCount);
    }

    public function test_the_fourth_daily_rest_is_eleven_hours(): void
    {
        $this->assertSame(540, DriverState::fresh(1, null, 2700, null, 2)->dailyRestMinutes());
        $this->assertSame(660, DriverState::fresh(1, null, 2700, null, 3)->dailyRestMinutes());
    }
}
