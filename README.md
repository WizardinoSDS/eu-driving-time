# eu-driving-time

A driving-time simulator for trucks under EU Regulation 561/2006. Give it a route as a list of
points with driving minutes and countries, and it tells you when the truck arrives (ETA) or when it must
leave to arrive on time (ETD), with the breaks, daily and weekly rests and national driving bans in between.

Extracted from a production transport management system, where it plans real truck routes.

> **This is a planning simulation, not a compliance or enforcement tool.** It models the rules listed
> below and nothing else; national rules beyond 561/2006 are not modelled, and its output is no
> substitute for the tachograph, the regulation or legal advice.

## Install

```bash
composer require wizardinosds/eu-driving-time
```

Requires PHP 8.2+ and [`nesbot/carbon`](https://carbon.nesbot.com/) 3.

## Quick start

```php
use Carbon\Carbon;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;

$points = [
    new RoutePoint(1, 0, 'DE', 48.14, 11.58),     // sequence, minutes from previous, country, lat, lng
    new RoutePoint(2, 300, 'DE', 49.45, 11.08),
    new RoutePoint(3, 360, 'CZ', 50.08, 14.43),
    new RoutePoint(4, 240, 'PL', 51.11, 17.03),
];

$simulator = new Simulator();
$result = $simulator->simulateEta($points, 1, Carbon::parse('2026-03-02 06:00', 'Europe/Berlin'));

echo $result['eta']->toIso8601String();           // 2026-03-03T07:30:00+01:00
foreach ($result['itinerary'] as $event) {
    echo "{$event['type']} {$event['start']->format('D H:i')} -> {$event['end']->format('D H:i')}\n";
}
```

The truck drives 4.5 h, takes a 45 min break, drives to the end of its 9 h day, rests 9 h and finishes the
next morning. Everything is returned in the timezone of the clock you pass in.

### Working backwards: ETD

```php
$result = $simulator->simulateEtd($points, Carbon::parse('2026-03-04 12:00', 'Europe/Berlin'));

echo $result['etd']->toIso8601String();           // the latest departure that still arrives at noon
```

`simulateEtd` walks the route in reverse with the same breaks, daily rests and bans. It does not insert
weekly rests, and it does not take stopovers, a weekly-rest position or a resting driver; use
`simulateEta` when you need those.

## API

All durations are minutes. Points may be passed in any order: the engine sorts them by `sequence`.
An empty list of points returns the start time as the ETA and an empty itinerary.

### `RoutePoint`

```php
new RoutePoint(int $sequence, float $minutesFromPrevious, string $countryCode, ?float $lat = null, ?float $lng = null)
```

`countryCode` is an ISO 3166-1 alpha-2 code, trimmed and upper-cased (`' de '` becomes `'DE'`).
Coordinates are optional: without them the simulation still runs, and the itinerary carries `null`
coordinates. A point without coordinates is treated as *inside* any bounding-box ban, because its position
is unknown and the ban therefore applies.

### `Simulator::simulateEta()`

```php
simulateEta(
    array $points,                         // list<RoutePoint>
    int $startSequence,                    // points below this sequence are skipped
    CarbonInterface $now,                  // departure time; the result keeps its timezone
    array $bansByCountry = [],
    int $driverCount = 1,                  // 1 = solo, 2 = crew
    int $initialBlockMinutes = 270,        // driving left in the current 4.5 h block
    int $initialDailyMinutes = 540,        // driving left today; 0 = the day is used up
    int $weeklyRestMinutes = 2700,         // length of the weekly rest when one falls due
    ?CarbonInterface $workWeekStart = null,    // end of the last weekly rest; null = the week starts at $now
    ?CarbonInterface $restingSince = null,     // when the rest the driver is in right now began
    array $stopovers = [],
    ?int $crewDriveMinutes = null,         // crew: combined driving left today
    ?int $crewProgramMinutes = null,       // crew: what is left of the 21 h program
    ?int $soloProgramMinutes = null,       // solo: what is left of the 13/15 h program (0-900); ignored by a crew
    ?int $weekDrivenMinutes = null,        // driving so far in the fixed week of $now; information only, see "Weekly driving limits"
    ?int $lastWeekDrivenMinutes = null,    // driving in the fixed week before it; information only
): array                                   // ['eta' => ..., 'itinerary' => [...], 'stats' => [...]]
```

### `Simulator::simulateEtd()`

```php
simulateEtd(array $points, CarbonInterface $arrival, array $bansByCountry = [], int $driverCount = 1,
            int $initialBlockMinutes = 270, int $initialDailyMinutes = 540): array
// ['etd' => ..., 'itinerary' => [...], 'stats' => [...]]
```

### `$bansByCountry`

Driving bans, keyed by country code (case-insensitive). Each country maps to a list of bans:

```php
[
    'DE' => [
        [
            'start' => Carbon::parse('2026-03-01 00:00', 'Europe/Berlin'),   // CarbonInterface, required
            'end'   => Carbon::parse('2026-03-01 22:00', 'Europe/Berlin'),   // CarbonInterface, required
            'bounding_box' => ['min_lat' => 47.0, 'max_lat' => 55.0, 'min_lng' => 6.0, 'max_lng' => 15.0],  // optional
            'scope_type' => 'sunday',                                         // optional, carried along, no effect
        ],
    ],
]
```

Bans may be given in any order and may touch or overlap; the driver waits out each in turn, so consecutive bans produce consecutive `ban_wait` events.

A truck inside a country during `start`..`end` waits for the ban to end. It stops exactly at `start`, however coarse the route points are, and a clock exactly at `end` is already free. The optional `bounding_box`
limits the ban to a region: a point with coordinates outside the box is not affected (a missing side of the
box means unbounded). A point without coordinates is treated as inside. The library ships no ban data:
you supply the bans for the days and countries you care about.

A ban of 8 hours or more is turned into a daily rest (`smart_daily_rest`) by design, because a driver
stopped that long rests anyway; if the driver has just taken a rest (a rest event, or a stop that counts as
a rest, see `$stopovers`), the ban stays a plain `ban_wait`. Bans that touch are judged together: waits that
touch each other and add up to 8 hours or more become one rest, which starts where the first wait started and
is rounded up to the minute. Any wait of 45 minutes or more (touching waits added together) also resets the
4 h 30 driving block, like a break.

Going forward (`simulateEta`, `simulateLeg`), a ban wait that reaches the weekly deadline, of any length, and
even when the driver has just rested, is the weekly rest instead: it starts where the wait starts, lasts at
least `$weeklyRestMinutes` (a ban of 24 h or more is the weekly rest for as long as it lasts), uses up none of the
reduced daily rests, and moves the weekly deadline to its end + 144 h. Touching waits count together, and a wait
ending exactly on the deadline is included. The backward walk has no weekly deadline, so `simulateEtd` keeps such
a ban a daily rest.

### `$stopovers`

Stops along the way (loading, unloading, a ramp, a ferry): the clock runs but nothing is driven. Only
`simulateEta` accepts them.

```php
[
    [
        'after_sequence' => 2,        // the truck stands still after this point
        'minutes' => 90,              // how long
        'type' => 'loading',          // free text: it becomes the 'type' of the itinerary event
        'stop_id' => 7,               // optional, yours, copied to the event (null when left out)
        'stop_sequence' => 1,         // optional, order among stops after the same point (null in the event when left out)
        'until' => '2026-03-02T18:00:00+01:00', // optional: do not leave before this time (e.g. a ferry departure)
        'resets_crew' => false,       // optional: the load continues on a fresh crew (limits and weekly clock reset)
        'note' => 'Loading dock 3',   // optional
    ],
]
```

`until` is parsed with `Carbon::parse()`, so give it an explicit UTC offset; without one it is read in
PHP's default timezone.

A stop is a stay, and one rule decides what it amounts to, by its whole duration (`until` included, so a ferry
that waits until its departure counts for the full wait). It is the same rule as `DriverState::afterStay()`
(see `Simulator::restOfStay()` and the `StayRest` enum):

| Stay | Effect |
| --- | --- |
| under 45 min | nothing changes |
| 45 min up to the daily rest due | counts as the 45 min break: the 4 h 30 block starts from zero; the day and the reduced rests stay as they were |
| the daily rest due (9 h for a crew, and for a solo driver while he has reduced rests left; else 11 h) | a daily rest: the day is refilled; a solo driver's stay under 11 h uses up one of the three reduced rests |
| as long as the weekly rest | the weekly rest: the day is refilled, the reduced rests are given back, and the weekly deadline moves to its end + 144 h |

A stop that carries the clock across the weekly deadline without being a weekly rest itself is followed by
exactly one weekly rest. A stop as long as the weekly rest is that rest: nothing is added after it. With
`resets_crew` the weekly clock restarts instead, so none is due.

### Result

`$result['itinerary']` is a list of events in time order. Each has `type`, `start` and `end` (Carbon, in the
input timezone), `duration_min` and `coords` (`['lat' => ..., 'lng' => ...]`, or `null`; the values are
`null` when the points have no coordinates). `drive`, `ban_wait` and `smart_daily_rest` events also carry the
`country`; breaks, daily rests and crew events carry no `country`, while weekly rests and stopovers have
`country` set to `null`. Some events carry a `note`. Stopover events also carry `stop_id` and `stop_sequence`
(`null` when the stop did not give them). Consecutive drives in one country are merged into one event, in
`simulateEtd` too, and a drive shorter than 3 seconds never appears: its time goes into the event beside it.

| `type` | Meaning |
| --- | --- |
| `drive` | Driving, split at country changes, breaks and rests |
| `break_45min` | The 45 min break after a 4.5 h block (solo driver) |
| `daily_rest` | Daily rest: 9 h (reduced) until three have been taken since the last weekly rest, then 11 h |
| `smart_daily_rest` | A driving ban of 8 h or more absorbed into a daily rest |
| `ban_wait` | Waiting for a shorter driving ban to end |
| `weekly_rest` | Weekly rest, when the weekly deadline falls due, when a driving ban of 24 h or more is absorbed into a rest, or when a ban wait reaches the weekly deadline |
| `crew_change` | 5 min driver swap after a 4.5 h block (crew) |
| `crew_rest` | Daily rest of a crew |
| *your own* | The `type` string of each stopover you passed in |

`$result['stats']` holds `total_driving_min`, `break_count`, `crew_change_count`, `ban_wait_count`,
`daily_rest_count`, `weekly_rest_count`, `total_rest_min`, `driver_count`, `final_block_remaining_min` and
`final_daily_remaining_min`, with the same keys in `simulateEta`, `simulateEtd`, a leg's `stats` and when there is
nothing to drive (then the two `final_*` figures are what the driver had at the start). A rest of 24 h or more
(for example a long driving ban) is counted only in `weekly_rest_count`, not in `daily_rest_count` too.
All three results (`simulateEta`, `simulateEtd`, and a leg's `stats`) also carry `weekly_limit_at` and
`weekly_limit_kind`, see below.

### Weekly driving limits (information only)

Regulation 561/2006 caps driving at 56 h in a fixed week (Monday 00:00 UTC to Sunday 24:00 UTC) and at 90 h in
two consecutive fixed weeks. The simulator does **not** stop at these limits: the ETA, the ETD and the itinerary
are the same with or without week figures. It only reports, after the itinerary is done, when the limit would be
passed:

- `stats['weekly_limit_at']`: ISO 8601 moment at which the driving in the itinerary would first exceed the limit,
  or `null` when it never does;
- `stats['weekly_limit_kind']`: `'56h'` or `'90h'`, whichever bites first, or `null`.

Tell it what the driver has already driven: pass `$weekDrivenMinutes` (this fixed week) and
`$lastWeekDrivenMinutes` (the one before) to `simulateEta`, or put them on the `DriverState`
(`weekDrivenMin`, `lastWeekDrivenMin`; `week_driven_min`, `last_week_driven_min` and `week_start` in the array).
Without figures the count starts from 0 at departure. For a crew, `weeklyLimitIn()` takes it that the two drivers
share the driving equally: each minute of crew driving uses half a minute of each driver's counter, so the
figures you pass are per driver (pass those of the driver with the smaller headroom) and the crew as a whole can
drive twice the headroom before the limit is reported. `simulateEtd` counts from 0 on its own itinerary. A rest does not empty the counters; only passing
Monday 00:00 UTC does. A leg's `exitState` carries the figures rolled to the week of its arrival, so chained legs
report the same first moment as one whole route; a state given without figures stays without.
`Simulator::weeklyLimitIn()`, `fixedWeekStart()` and `weekDrivingHeadroom()` are public, pure helpers.

### Chaining legs

`simulateLeg($points, $departAt, DriverState $entryState, $bansByCountry, $workWeekStart)` simulates one
leg and returns a `LegResult` (`departure`, `arrival`, `itinerary`, `stats`, `exitState`). Pass its
`exitState` (a `DriverState`) into the next leg to carry the driver's hours across a multi-leg plan.
`DriverState::fresh()` starts a rested driver; `DriverState::resuming()` starts a partly used one; states
convert to and from arrays with `toArray()` and `fromArray()`. A solo state carries the moment its 13/15 h
program ends (`soloProgramUntil`, `solo_program_until` in the array; `null` = the whole program from the first
move, and a state saved before the key existed loads that way), a crew state the moment its 21 h program ends.
The state also carries the driver's fixed-week driving (see "Weekly driving limits"); no rest empties it.
`afterStay($minutes)` gives the state after the driver stood still that long, by the same rule as a stop
(see `$stopovers`); a stay that is only a break leaves the program as it was.

## Rules applied

| Rule | Value |
| --- | --- |
| Continuous driving block | 4 h 30 (270 min) |
| Break after a block | 45 min. Any stay of 45 min or more (a stop, a ban wait) counts as a break and starts a new block |
| Daily driving | 9 h (540 min), driven to the last minute: the daily rest does not come for the last 15 minutes. The 10 h extended day allowed by the regulation (twice a week) is not applied: days are planned at 9 h |
| Daily rest | 11 h normal, 9 h reduced, at most 3 reduced rests between weekly rests |
| Weekly rest | 45 h (2700 min) by default; pass `weeklyRestMinutes: 1440` for a reduced 24 h rest |
| Weekly rest due | at the latest 144 h (6 x 24 h) after the end of the previous one |
| Ban converted to a daily rest | ban of 8 h or more |
| Solo, daily program | The daily rest starts at the latest 24 h after the end of the previous one, so a solo day is at most 15 h (900 min) from the end of the rest while reduced rests are left (a 9 h rest follows) and 13 h after the third (an 11 h rest follows). Everything counts, not only driving: ramps, bans and breaks run the clock. The program starts at the first move after a rest, or from `soloProgramMinutes` / `DriverState::$soloProgramUntil` when the driver is already part-way through it; a daily or weekly rest, a stay that is one, or a ban absorbed into a rest clears it. The backward walk (ETD) applies it too |
| Crew, driver swap | 5 min after each 4.5 h block |
| Crew, driving | 18 h (1080 min) combined in the 30 h window, then a 9 h rest (rest before the driver swap, in both directions) |
| Crew, program | 21 h (1260 min) counted from the end of a rest; everything counts, not only driving |
| Weekly driving | 56 h per fixed week and 90 h per two consecutive fixed weeks (UTC): reported in `stats` as `weekly_limit_at` / `weekly_limit_kind`, never enforced |

## What it does not do

- It does not plan a route. You bring the points (from OSRM, HERE, Google, GPS history, ...); see
  [`examples/osrm.php`](examples/osrm.php) for one way to build them.
- It does not know driving bans. You bring the bans for your countries and dates.
- It does not model national rules beyond Regulation 561/2006, working-time law, or the split-break and
  other options of the regulation that are not listed above.
- It is not a tachograph and gives no legal guarantee of compliance.

## Example with OSRM

`examples/osrm.php` asks the public OSRM demo router for Bucharest to Cluj-Napoca and prints the ETA and
itinerary. It needs network access and is not part of the test suite:

```bash
php examples/osrm.php
```

## Tests

```bash
composer install
vendor/bin/phpunit
```

## License

MIT, see [LICENSE](LICENSE).
