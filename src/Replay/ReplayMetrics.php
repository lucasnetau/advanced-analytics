<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace EdgeTelemetrics\AdvancedAnalytics\Replay;

use DateTimeImmutable;
use EdgeTelemetrics\AdvancedAnalytics\Finding\EvidenceAxis;

/**
 * Reduces a replay to the numbers used to compare library versions.
 *
 * Everything else (episode rates, time in alert, gap analysis) can be
 * recomputed from the transition log when it is actually needed.
 */
final class ReplayMetrics
{
    /** @var array<int, string> */
    public const array HIGH_SIDE = [
        'trending_up',
        'positive_cusum',
        'ewma_high',
        'forecast_deviation_high',
        'baseline_drifting',
        'band_exceeded',
        'step_increase',
        'rapid_change',
        'increasing_rate',
    ];

    /** @var array<int, string> */
    public const array LOW_SIDE = [
        'trending_down',
        'negative_cusum',
        'ewma_low',
        'forecast_deviation_low',
        'step_decrease',
        'decreasing_rate',
    ];

    /** @var array<int, string> */
    public const array HEALTH = [
        'sample_gap',
        'flatline',
        'sensor_stuck',
        'signal_saturated',
        'resolution_loss',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function compute(ReplayResult $result, ReplayManifest $manifest): array
    {
        $failure = $manifest->failureTime();
        $timezone = $manifest->timezoneObj();

        $firstSeen = [];
        $firstHighSide = null;
        $milestones = [];
        $normalEpisodes = [];
        $normalTransitions = [];
        $clears = [];
        $perKey = [];

        foreach ($result->getTransitions() as $transition) {
            $key = $transition['key'];
            $state = $transition['state'];
            $when = ReplayManifest::parse($transition['datetime'], $timezone);
            $afterFailure = $failure === null || $when >= $failure;

            $perKey[$key] = ($perKey[$key] ?? 0) + 1;
            $firstSeen[$key][$state] ??= $when;

            if ($state === 'cleared') {
                $clears[$key] = ($clears[$key] ?? 0) + 1;
            }

            $isHighSide = in_array($transition['finding'], self::HIGH_SIDE, true);
            $isLowSide = in_array($transition['finding'], self::LOW_SIDE, true);

            if ($manifest->isNormalWindow($when)) {
                $normalTransitions[$key] = ($normalTransitions[$key] ?? 0) + 1;
                if ($state === 'pending') {
                    $normalEpisodes[$key] = ($normalEpisodes[$key] ?? 0) + 1;
                }
            }

            if (!$afterFailure || !$isHighSide) {
                continue;
            }

            if ($state === 'pending' && $firstHighSide === null) {
                $firstHighSide = ['key' => $key, 'datetime' => $transition['datetime'], 'when' => $when];
            }

            if (in_array($state, ['pending', 'active', 'confirmed'], true)) {
                $milestones[$key][$state] ??= [
                    'seconds' => self::offset($when, $failure),
                    'datetime' => $transition['datetime'],
                ];
            }
        }

        $firstActionable = null;
        $firstConfirmed = null;
        foreach ($milestones as $key => $states) {
            if ($firstActionable === null && isset($states['active'])) {
                $firstActionable = ['key' => $key, 'seconds' => $states['active']['seconds'], 'datetime' => $states['active']['datetime']];
            }
            if ($firstConfirmed === null && isset($states['confirmed'])) {
                $firstConfirmed = ['key' => $key, 'seconds' => $states['confirmed']['seconds'], 'datetime' => $states['confirmed']['datetime']];
            }
        }

        $preFailureHighSide = [];
        foreach ($result->getTransitions() as $transition) {
            $when = ReplayManifest::parse($transition['datetime'], $timezone);
            if ($failure !== null && $when < $failure && in_array($transition['finding'], self::HIGH_SIDE, true)) {
                $preFailureHighSide[$transition['key']][] = $transition['datetime'];
            }
        }

        return [
            'sensor_id' => $result->getSensorId(),
            'rows' => $result->getRowCount(),
            'transitions' => $result->count(),
            'keys' => count($perKey),
            'failure_at' => $manifest->failureAt,
            'labels_provisional' => $manifest->labelsProvisional,
            'first_candidate' => $firstHighSide === null ? null : [
                'key' => $firstHighSide['key'],
                'seconds' => self::offset($firstHighSide['when'], $failure),
                'datetime' => $firstHighSide['datetime'],
            ],
            'first_actionable' => $firstActionable,
            'first_confirmed' => $firstConfirmed,
            'pre_failure_high_side' => $preFailureHighSide,
            'milestones' => $milestones,
            'normal_window_episodes' => $normalEpisodes,
            'normal_window_transitions' => $normalTransitions,
            'clear_count' => $clears,
            'transitions_per_key' => $perKey,
            'consensus' => self::consensusProfile($result),
        ];
    }

    /**
     * How often the level detectors fire together, and how often something
     * independent of level agrees with them.
     *
     * @return array{observations: int, level_only: int, corroborated: int, max_findings_in_one_observation: int}
     */
    private static function consensusProfile(ReplayResult $result): array
    {
        $byDatetime = [];
        foreach ($result->getTransitions() as $transition) {
            if (in_array($transition['state'], ['active', 'confirmed'], true)) {
                $byDatetime[$transition['datetime']][] = $transition['key'];
            }
        }

        $levelOnly = 0;
        $corroborated = 0;
        $max = 0;

        foreach ($byDatetime as $keys) {
            $max = max($max, count($keys));
            $axes = [];
            foreach ($keys as $key) {
                $axis = EvidenceAxis::forFinding(substr($key, strpos($key, ':') + 1));
                if ($axis !== null) {
                    $axes[$axis->value] = true;
                }
            }
            if (isset($axes[EvidenceAxis::LEVEL->value])) {
                count($axes) > 1 ? $corroborated++ : $levelOnly++;
            }
        }

        return [
            'observations' => count($byDatetime),
            'level_only' => $levelOnly,
            'corroborated' => $corroborated,
            'max_findings_in_one_observation' => $max,
        ];
    }

    private static function offset(DateTimeImmutable $when, ?DateTimeImmutable $failure): ?float
    {
        if ($failure === null) {
            return null;
        }
        return (float)round(($when->getTimestamp() - $failure->getTimestamp())
            + ($when->format('u') - $failure->format('u')) / 1_000_000, 3);
    }
}
