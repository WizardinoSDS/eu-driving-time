<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\LegResult;
use PHPUnit\Framework\TestCase;

final class LegResultTest extends TestCase
{
    public function test_an_empty_leg_arrives_when_it_departs_and_keeps_the_state(): void
    {
        $state = DriverState::fresh(1);
        $leg = LegResult::empty(Carbon::parse('2026-01-05 08:00:00'), $state);

        $this->assertTrue($leg->departure->equalTo($leg->arrival));
        $this->assertSame($state, $leg->exitState);
        $this->assertSame(0.0, $leg->durationMinutes());
        $this->assertSame([], $leg->toArray()['itinerary']);
    }
}
