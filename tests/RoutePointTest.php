<?php

namespace EuDrivingTime\Tests;

use EuDrivingTime\RoutePoint;
use PHPUnit\Framework\TestCase;

final class RoutePointTest extends TestCase
{
    public function test_country_code_is_trimmed_and_uppercased(): void
    {
        $p = new RoutePoint(1, 12.5, ' de ');
        $this->assertSame('DE', $p->countryCode);
        $this->assertNull($p->lat);
    }

    public function test_negative_minutes_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RoutePoint(1, -1.0, 'RO');
    }
}
