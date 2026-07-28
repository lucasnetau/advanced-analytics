<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Detector;

use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\Evidence;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Stats;
use function abs;
use function array_slice;
use function count;
use function min;
use function round;

/**
 * Sensor health detector — detects operational failures.
 *
 * Monitors sample gaps, flatlines, and stuck sensors.
 * Maintains previous datetime and recent values buffer.
 */
class SensorHealthDetector implements DetectorInterface
{
    const float MAX_SAMPLE_AGE = 300.0;
    const int FLATLINE_COUNT = 10;
    const int STUCK_COUNT = 20;
    const float STUCK_THRESHOLD = 0.001;

    protected ?string $prevDatetime = null;
    protected array $recentValues = [];
    protected array $seenFindings = [];

    public static function requires(): array
    {
        return [Feature::RAW];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return true;
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $raw = (float)$raw;
        $datetime = $features->getDatetime();

        $this->recentValues[] = $raw;
        if (count($this->recentValues) > self::STUCK_COUNT) {
            $this->recentValues = array_slice($this->recentValues, -self::STUCK_COUNT);
        }

        $sampleAge = null;
        if ($this->prevDatetime !== null) {
            $t1 = new \DateTimeImmutable($this->prevDatetime);
            $t2 = new \DateTimeImmutable($datetime);
            $sampleAge = (float)$t2->format('U.u') - (float)$t1->format('U.u');
        }
        $this->prevDatetime = $datetime;

        return $this->evaluate($features, $sampleAge);
    }

    public function evaluate(FeatureVector $features, ?float $sampleAge = null): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $raw = (float)$raw;
        $datetime = $features->getDatetime();
        $results = [];
        $activeFindings = [];

        // Sample gap
        if ($sampleAge !== null && $sampleAge > self::MAX_SAMPLE_AGE) {
            $results[] = new AnalyticalFinding(
                detector: 'health', finding: 'sample_gap', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round($sampleAge / (self::MAX_SAMPLE_AGE * 5), 2)),
                evidence: [new Evidence(Feature::SAMPLE_AGE, $sampleAge, 60, self::MAX_SAMPLE_AGE)],
                severity: $sampleAge > self::MAX_SAMPLE_AGE * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'sample_gap';
        } elseif (isset($this->seenFindings['sample_gap'])) {
            $results[] = new AnalyticalFinding(
                detector: 'health', finding: 'sample_gap', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Flatline
        $flatCount = Stats::countConsecutiveIdentical($this->recentValues);
        if ($flatCount >= self::FLATLINE_COUNT) {
            $results[] = new AnalyticalFinding(
                detector: 'health', finding: 'flatline', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round($flatCount / (self::FLATLINE_COUNT * 3), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, null, null)],
                severity: $flatCount > self::FLATLINE_COUNT * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'flatline';
        } elseif (isset($this->seenFindings['flatline'])) {
            $results[] = new AnalyticalFinding(
                detector: 'health', finding: 'flatline', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Stuck
        $isStuck = Stats::isStuck($this->recentValues, self::STUCK_THRESHOLD);
        if ($isStuck && count($this->recentValues) >= self::STUCK_COUNT) {
            $range = Stats::range($this->recentValues);
            $results[] = new AnalyticalFinding(
                detector: 'health', finding: 'sensor_stuck', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round(1.0 - ($range / (abs($raw) * self::STUCK_THRESHOLD + 0.001)), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, null, null)],
                severity: 1, datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'sensor_stuck';
        } elseif (isset($this->seenFindings['sensor_stuck'])) {
            $results[] = new AnalyticalFinding(
                detector: 'health', finding: 'sensor_stuck', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        $this->seenFindings += array_flip($activeFindings);
        return $results;
    }

    public function getState(): array
    {
        return [
            'prevDatetime' => $this->prevDatetime,
            'recentValues' => $this->recentValues,
            'seenFindings' => array_keys($this->seenFindings),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->prevDatetime = $state['prevDatetime'] ?? null;
        $this->recentValues = $state['recentValues'] ?? [];
        $this->seenFindings = array_flip($state['seenFindings'] ?? []);
    }
}
