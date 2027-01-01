<?php

namespace App\Services;

use Illuminate\Support\Str;

final class TripEvidence
{
    private const KINDS = 'start navigation.start pause resume end route qr arrival arrival.confirmed gps.sample gps.unavailable marker.frame sensor.event walking.decision geometry.start geometry.step geometry.intervalRejected geometryCorrection dr.gate dr.turnCorrection dr.headingRejected dr.departureBlocked dr.crossing door.accepted door.rejected door.resumed reroute.request reroute.response reroute.committed reroute.failed reroute.rejected reroute.cancel reroute.blocked error';

    private const REASONS = 'competing-route-legs awaiting-outward-motion aborted http intent feedback manual-confirmation gps-ready access-ready replacement-ready geometry-wait active geometry-timeout detached ambiguous outside matched access-point-not-on-route ambiguous-route ambiguous-wall arrival background blind-distance-mode-or-transfer blind-illegal-progress-or-snap blind-invalid-or-stale-measurement blind-projection-outside blind-untrusted-or-unpaired-step busy-or-cooldown commit-owner-invalid constraint-or-gps-recovery course-samples denied departure-or-request-context-changed direction door-approach door-partial-approach empty-route endpoint-outside floor-mismatch geometry geometry-constraint gps gps-walking-gate gyro-at-turn hold incomplete-door-prefix insufficient-offset invalid-context invalid-coordinate invalid-departure-episode invalid-geometry-input invalid-interval invalid-or-denied-door invalid-route-nearby-origin-or-destination invalid-step invalid-stride-or-time legal-raw live-door-crossing local-door-boundary manual matched-passage missing-area-transition missing-directional-grant missing-or-ambiguous-door network no-certified-door no-legal-candidate no-legal-step no-live-access observed-branch-departure ordered-opening out-of-order outside-opening outside-route-opening qr ready request-owner-unavailable reroute reroute-progress resume reverse-crossing reverse-door route-correction segment-mismatch sensor skipped-door stale-or-unverified-origin stale-route-or-snapshot start-outside-or-ambiguous step step-budget-exceeded timeout unavailable uncertified-route uncovered-interval unknown untrusted-heading-or-position untrusted-or-unpaired-step unverified-origin unverified-turn-crossing waiting wall-slide wall-slide-route-recovery wrong-area-or-access';

    private const STEPS = 'stepArriveDestination stepChangeFloor stepContinueInArea stepContinueOnRoute stepEnterArea stepEnterAreaViaEntrance stepEnterNextSahn stepGoToArea stepGoToAreaViaEntrance stepMoveToDoor stepPassConnection stepPassDoor stepPassSahn stepStart stepTurnBack stepTurnLeft stepTurnRight stepUseNamedEntrance stepUseStairs unknown';

    private static function fields($row, string $keys): void
    {
        abort_unless(is_array($row) && ! array_diff(array_keys($row), explode(' ', $keys)), 422);
    }

    private static function number($value, $min, $max): void
    {
        abort_unless((is_int($value) || is_float($value)) && $value >= $min && $value <= $max, 422);
    }

    private static function items($items, int $max): array
    {
        abort_unless(is_array($items) && array_is_list($items) && count($items) <= $max, 422);

        return $items;
    }

    private static function point($point): void
    {
        abort_unless(count(self::items($point, 2)) === 2, 422);
        self::number($point[0], -180, 180);
        self::number($point[1], -90, 90);
    }

    private static function context(array $data): void
    {
        foreach (['floor', 'toFloor', 'stepFloor', 'measurementFloor', 'fixFloor', 'anchorFloor'] as $key) {
            if (array_key_exists($key, $data)) {
                self::number($data[$key], -100, 500);
            }
        }
        foreach (['door', 'access', 'segment', 'step', 'count', 'routeM', 'accuracy', 'heading', 'elapsed', 'markerM', 'snapshotAge', 'along', 'nextStep', 'policyVersion', 'status', 'offset', 'routeDistance', 'uncertainty', 'index'] as $key) {
            if (array_key_exists($key, $data)) {
                self::number($data[$key], -1000000, 2147483647);
            }
        }
    }

    public static function validate(array $body, int $now): void
    {
        self::fields($body, 'tester trip batch frontend captureBackend dropped events');
        foreach (['tester', 'trip', 'batch'] as $id) {
            abort_unless(Str::isUuid($body[$id] ?? null, 4), 422);
        }
        abort_unless(is_string($body['frontend'] ?? null) && preg_match('/^[a-f0-9]{7,40}$/D', $body['frontend']), 422);
        abort_unless(is_string($body['captureBackend'] ?? null) && preg_match('/^(unknown|[a-f0-9]{7,40})$/D', $body['captureBackend']), 422);
        self::number($body['dropped'] ?? null, 0, 2147483647);
        $seq = 0;
        foreach (self::items($body['events'] ?? null, 80) as $event) {
            self::fields($event, 'seq at mono revision kind reason floor stepFloor measurementFloor fixFloor anchorFloor door access segment step count routeM accuracy heading elapsed markerM gps raw corrected marker origin enabled matched estimated segments steps truncated snapshotAge along nextStep policyVersion status routeDistance uncertainty layoutVersion accessVersion geometrySource aborted window decision routeBuild');
            foreach (['seq', 'at', 'mono', 'revision'] as $key) {
                abort_unless(is_int($event[$key] ?? null), 422);
            }
            self::number($event['seq'], $seq + 1, 2147483647);
            $seq = $event['seq'];
            self::number($event['at'], $now - 86400000, $now + 300000);
            self::number($event['mono'], 0, 9007199254740991);
            self::number($event['revision'], 0, 2147483647);
            abort_unless(in_array($event['kind'] ?? null, explode(' ', self::KINDS), true), 422);
            if (array_key_exists('reason', $event)) {
                abort_unless(in_array($event['reason'], explode(' ', self::REASONS), true), 422);
            }
            self::context($event);
            foreach (['layoutVersion', 'accessVersion'] as $key) {
                if (array_key_exists($key, $event)) {
                    abort_unless(is_string($event[$key]) && preg_match('/^[a-f0-9]{64}$/D', $event[$key]), 422);
                }
            }
            if (array_key_exists('geometrySource', $event)) {
                abort_unless(in_array($event['geometrySource'], ['live', 'lease', 'local', 'unavailable'], true), 422);
            }
            if (array_key_exists('decision', $event)) {
                abort_unless(in_array($event['decision'], ['arrival', 'reroute', 'gps', 'step', 'hold'], true), 422);
            }
            if (array_key_exists('window', $event)) {
                $window = $event['window'];
                self::fields($window, 'floor toFloor segment index door access routeM type offset points point');
                self::context($window);
                if (array_key_exists('point', $window)) {
                    self::point($window['point']);
                }
                abort_unless(in_array($window['type'] ?? null, explode(' ', self::STEPS), true), 422);
                foreach (self::items($window['points'] ?? null, 12) as $point) {
                    self::point($point);
                }
            }
            foreach (['enabled', 'matched', 'estimated', 'truncated', 'aborted'] as $key) {
                if (array_key_exists($key, $event)) {
                    abort_unless(is_bool($event[$key]), 422);
                }
            }
            foreach (['gps', 'raw', 'corrected', 'marker', 'origin'] as $key) {
                if (array_key_exists($key, $event)) {
                    abort_if($key === 'origin' && $event['kind'] !== 'reroute.request', 422);
                    self::point($event[$key]);
                }
            }
            if (array_key_exists('routeBuild', $event)) {
                abort_unless($event['kind'] === 'route' && is_string($event['routeBuild'])
                    && preg_match('/^(unknown|[a-f0-9]{7,40})$/D', $event['routeBuild']), 422);
            }
            if ($event['kind'] !== 'route') {
                abort_if(array_key_exists('segments', $event) || array_key_exists('steps', $event), 422);

                continue;
            }
            foreach (self::items($event['segments'] ?? null, 24) as $segment) {
                self::fields($segment, 'floor segment points index toFloor transfer');
                self::context($segment);
                if (array_key_exists('transfer', $segment)) {
                    abort_unless(is_bool($segment['transfer']), 422);
                }
                foreach (self::items($segment['points'] ?? null, 512) as $point) {
                    self::point($point);
                }
            }
            foreach (self::items($event['steps'] ?? null, 128) as $step) {
                self::fields($step, 'floor toFloor segment door access routeM type point index');
                self::context($step);
                abort_unless(in_array($step['type'] ?? null, explode(' ', self::STEPS), true), 422);
                if (array_key_exists('point', $step)) {
                    self::point($step['point']);
                }
            }
        }
        abort_unless($seq, 422);
    }
}
