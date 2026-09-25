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
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use function abs;
use function max;
use function round;
use function sqrt;

/**
 * Seasonal deviation detector — compares current values against the
 * time-of-day baseline the parameter has historically shown at this hour.
 *
 * ponytail: hour-of-day buckets only. Weekly/day-of-week seasonality would
 * multiply buckets by 7 — add when daily patterns prove too coarse.
 *
 * Judges against history before learning from the current sample, so a
 * deviation never dilutes its own baseline.
 *
 * Emits:
 *   - seasonal_deviation_high (persistent, value far above hour-of-day expectation)
 *   - seasonal_deviation_low (persistent, value far below hour-of-day expectation)
 */
class SeasonalDeviationDetector implements DetectorInterface
{
    use TracksFindings;

    const int DEFAULT_BUCKET_COUNT = 24;
    const int DEFAULT_MIN_BUCKET_SAMPLES = 10;
    const float DEFAULT_Z_THRESHOLD = 3.0;

    protected int $bucketCount;
    protected int $minBucketSamples;
    protected float $zThreshold;

    /** @var array<int, array{sum: float, sumSq: float, n: int}> keyed by hour % bucketCount */
    protected array $buckets = [];

    public function __construct(
        int $bucketCount = self::DEFAULT_BUCKET_COUNT,
        int $minBucketSamples = self::DEFAULT_MIN_BUCKET_SAMPLES,
        float $zThreshold = self::DEFAULT_Z_THRESHOLD,
    ) {
        $this->bucketCount = $bucketCount;
        $this->minBucketSamples = $minBucketSamples;
        $this->zThreshold = $zThreshold;
    }

    public static function requires(): array
    {
        return [Feature::RAW];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $raw = (float)$raw;
        $hour = $this->bucketIndex($features->getDatetime());

        // Judge against history first, then learn — the current sample must
        // not dilute its own deviation.
        $findings = $hour === null ? [] : $this->judge($features, $raw, $hour);

        if ($hour !== null) {
            $bucket = $this->buckets[$hour] ?? ['sum' => 0.0, 'sumSq' => 0.0, 'n' => 0];
            $bucket['sum'] += $raw;
            $bucket['sumSq'] += $raw * $raw;
            $bucket['n']++;
            $this->buckets[$hour] = $bucket;
        }

        return $findings;
    }

    public function evaluate(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        $hour = $raw === null ? null : $this->bucketIndex($features->getDatetime());
        if ($raw === null || $hour === null) {
            return [];
        }

        return $this->judge($features, (float)$raw, $hour);
    }

    /**
     * @return array<int, AnalyticalFinding>
     */
    private function judge(FeatureVector $features, float $raw, int $hour): array
    {
        $datetime = $features->getDatetime();
        $bucket = $this->buckets[$hour] ?? null;

        if ($bucket === null || $bucket['n'] < $this->minBucketSamples) {
            return $this->advanceFindings([], 'seasonal', ['seasonal_deviation_high', 'seasonal_deviation_low'], $datetime);
        }

        $mean = $bucket['sum'] / $bucket['n'];
        $variance = max(0.0, $bucket['sumSq'] / $bucket['n'] - $mean * $mean);
        $sd = max(sqrt($variance), abs($mean) * 0.001, 1e-9);

        $z = ($raw - $mean) / $sd;
        $active = [];

        if ($z > $this->zThreshold) {
            $active[] = $this->finding('seasonal_deviation_high', $raw, $mean, $sd, $z, $datetime);
        } elseif ($z < -$this->zThreshold) {
            $active[] = $this->finding('seasonal_deviation_low', $raw, $mean, $sd, $z, $datetime);
        }

        return $this->advanceFindings(
            $active,
            'seasonal',
            ['seasonal_deviation_high', 'seasonal_deviation_low'],
            $datetime,
        );
    }

    private function finding(string $name, float $raw, float $mean, float $sd, float $z, string $datetime): AnalyticalFinding
    {
        $absZ = abs($z);

        return new AnalyticalFinding(
            detector: 'seasonal', finding: $name, state: FindingState::PENDING,
            certainty: 1.0, strength: min(1.0, (float)round(($absZ - $this->zThreshold) / $this->zThreshold, 2)),
            evidence: [new Evidence(
                Feature::RAW, $raw, (float)round($mean, 4),
                $mean + ($z > 0 ? 1 : -1) * $this->zThreshold * $sd,
            )],
            severity: $absZ > $this->zThreshold * 2 ? 2 : 1,
            datetime: $datetime, conditionActive: true,
        );
    }

    private function bucketIndex(string $datetime): ?int
    {
        try {
            $t = new \DateTimeImmutable($datetime);
        } catch (\Exception) {
            return null;
        }
        return (int)$t->format('G') % $this->bucketCount;
    }

    public function getState(): array
    {
        return [
            'buckets' => $this->buckets,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->buckets = $state['buckets'] ?? [];
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
