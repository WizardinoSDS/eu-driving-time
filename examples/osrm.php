<?php

/**
 * Bucharest to Cluj-Napoca: ask the public OSRM demo router for the route, turn its per-segment
 * durations into route points and let the simulator add breaks and rests.
 *
 * Run with: php examples/osrm.php   (needs network access; it is not part of the test suite)
 *
 * OSRM does not report which country a point lies in. This example drives inside Romania only, so every
 * point is tagged 'RO'. For routes that cross borders you need a country lookup on the coordinates
 * (for instance a reverse geocoder or a border polygon set) to fill in the right code per point.
 */

use Carbon\Carbon;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;

require __DIR__.'/../vendor/autoload.php';

$url = 'https://router.project-osrm.org/route/v1/driving/26.1025,44.4268;23.5899,46.7712'
    .'?overview=false&annotations=duration';

$context = stream_context_create([
    'http' => ['timeout' => 15, 'header' => "User-Agent: eu-driving-time-example\r\n"],
]);

$body = @file_get_contents($url, false, $context);

if ($body === false) {
    fwrite(STDERR, "Could not reach the OSRM router at {$url}\n");
    exit(1);
}

$durations = json_decode($body, true)['routes'][0]['legs'][0]['annotation']['duration'] ?? null;

if (! is_array($durations) || $durations === []) {
    fwrite(STDERR, "OSRM returned no route durations.\n");
    exit(1);
}

$points = [new RoutePoint(1, 0.0, 'RO')];

foreach ($durations as $index => $seconds) {
    $points[] = new RoutePoint($index + 2, $seconds / 60, 'RO');
}

$departure = Carbon::now('Europe/Bucharest');
$result = (new Simulator())->simulateEta($points, 1, $departure);

echo 'Departure: '.$departure->toDateTimeString()."\n";
echo 'ETA:       '.$result['eta']->toDateTimeString()."\n\n";

foreach ($result['itinerary'] as $event) {
    printf(
        "%-18s %s -> %s  (%s min)\n",
        $event['type'],
        $event['start']->format('D H:i'),
        $event['end']->format('D H:i'),
        $event['duration_min'],
    );
}
