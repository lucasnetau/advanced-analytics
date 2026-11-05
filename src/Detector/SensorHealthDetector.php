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
use function array_filter;
use function array_slice;
use function count;
use function min;
use function round;

/**
 * Sensor health detector — detects operational failures.
 *
 * Monitors sample gaps, flatlines, stuck sensors, signal saturation at
 * configured measurement limits, and resolution loss (a signal that suddenly
 * starts repeating values — quantization from an ADC/data-path fault).
 *
 * Maintains previous datetime, recent values buffer and delta statistics.
 */
class SensorHealthDetector implements DetectorInterface
{
    use TracksFindings;

    const float MAX_SAMPLE_AGE = 300.0;
    const int FLATLINE_COUNT = 10;
    const int STUCK_COUNT = 20;
    const float STUCK_THRESHOLD = 0.001;

    // Saturation: fraction of the recent window pinned at a measurement limit
    const int SATURATION_COUNT = 12;
    const float SATURATION_TOLERANCE_REL = 0.001;

    // Resolution loss: sudden rise in repeated consecutive values
    // ponytail: zero-delta-fraction jump is a heuristic; it self-clears the
    // baseline only after the condition ends (frozen while active). If false
    // positives appear on naturally repetitive signals, upgrade to a
    // distribution-shift test over delta magnitudes.
    const int RESOLUTION_WARMUP = 30;
    const float RESOLUTION_BASELINE_MAX = 0.5;
    const float RESOLUTION_JUMP = 0.4;
    const float RESOLUTION_EWMA_ALPHA = 0.02;

    protected ?float $upperLimit;
    protected ?float $lowerLimit;
    protected int $saturationCount;

    protected ?string $prevDatetime = null;
    /** @var float[] */
    protected array $recentValues = [];
    protected ?float $sampleAge = null;

    protected ?float $prevRaw = null;
    /** @var float[] signed deltas of the last STUCK_COUNT samples */
    protected array $recentDeltas = [];
    protected int $deltaCount = 0;
    protected ?float $baselineZeroFraction = null;
    protected bool $resolutionLossActive = false;

    public function __construct(
        ?float $upperLimit = null,
        ?float $lowerLimit = null,
        int $saturationCount = self::SATURATION_COUNT,
    ) {
        $this->upperLimit = $upperLimit;
        $this->lowerLimit = $lowerLimit;
        $this->saturationCount = $saturationCount;
    }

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

        // Delta tracking for resolution loss
        if ($this->prevRaw !== null) {
            $delta = $raw - $this->prevRaw;
            $this->recentDeltas[] = $delta;
            if (count($this->recentDeltas) > self::STUCK_COUNT) {
                $this->recentDeltas = array_slice($this->recentDeltas, -self::STUCK_COUNT);
            }
            $this->deltaCount++;
            if (!$this->resolutionLossActive) {
                $isZero = abs($delta) < 1e-12 ? 1.0 : 0.0;
                $this->baselineZeroFraction = $this->baselineZeroFraction === null
                    ? $isZero
                    : (1 - self::RESOLUTION_EWMA_ALPHA) * $this->baselineZeroFraction + self::RESOLUTION_EWMA_ALPHA * $isZero;
            }
        }
        $this->prevRaw = $raw;

        $this->sampleAge = null;
        if ($this->prevDatetime !== null) {
            $t1 = new \DateTimeImmutable($this->prevDatetime);
            $t2 = new \DateTimeImmutable($datetime);
            $this->sampleAge = (float)$t2->format('U.u') - (float)$t1->format('U.u');
        }
        $this->prevDatetime = $datetime;

        return $this->advanceFindings(
            $this->detect($features),
            'health',
            ['sample_gap', 'flatline', 'sensor_stuck', 'signal_saturated', 'resolution_loss'],
            $datetime,
        );
    }

    public function evaluate(FeatureVector $features): array
    {
        return $this->detect($features);
    }

    /**
     * @return AnalyticalFinding[]
     */
    private function detect(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $raw = (float)$raw;
        $datetime = $features->getDatetime();
        $sampleAge = $this->sampleAge;
        $active = [];

        // Sample gap
        if ($sampleAge !== null && $sampleAge > self::MAX_SAMPLE_AGE) {
            $active[] = new AnalyticalFinding(
                detector: 'health', finding: 'sample_gap', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round($sampleAge / (self::MAX_SAMPLE_AGE * 5), 2)),
                evidence: [new Evidence(Feature::SAMPLE_AGE, $sampleAge, 60, self::MAX_SAMPLE_AGE)],
                severity: $sampleAge > self::MAX_SAMPLE_AGE * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        // Flatline
        $flatCount = Stats::countConsecutiveIdentical($this->recentValues);
        if ($flatCount >= self::FLATLINE_COUNT) {
            $active[] = new AnalyticalFinding(
                detector: 'health', finding: 'flatline', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round($flatCount / (self::FLATLINE_COUNT * 3), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, null, null)],
                severity: $flatCount > self::FLATLINE_COUNT * 3 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        // Stuck
        $isStuck = Stats::isStuck($this->recentValues, self::STUCK_THRESHOLD);
        if ($isStuck && count($this->recentValues) >= self::STUCK_COUNT) {
            $range = Stats::range($this->recentValues);
            $active[] = new AnalyticalFinding(
                detector: 'health', finding: 'sensor_stuck', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round(1.0 - ($range / (abs($raw) * self::STUCK_THRESHOLD + 0.001)), 2)),
                evidence: [new Evidence(Feature::RAW, $raw, null, null)],
                severity: 1, datetime: $datetime, conditionActive: true,
            );
        }

        // Saturation at measurement limits
        $saturatedLimit = $this->saturatedLimit($raw);
        if ($saturatedLimit !== null) {
            $active[] = new AnalyticalFinding(
                detector: 'health', finding: 'signal_saturated', state: FindingState::PENDING,
                certainty: 1.0, strength: 1.0,
                evidence: [new Evidence(Feature::RAW, (float)count($this->recentValues), $saturatedLimit, $this->saturationCount)],
                severity: 1, datetime: $datetime, conditionActive: true,
            );
        }

        // Resolution loss: signal suddenly started repeating values
        $resolutionLoss = false;
        if ($this->baselineZeroFraction !== null
            && $this->deltaCount >= self::RESOLUTION_WARMUP
            && count($this->recentDeltas) >= self::STUCK_COUNT
        ) {
            $recent = count(array_filter($this->recentDeltas, fn(float $d) => abs($d) < 1e-12))
                / count($this->recentDeltas);
            $resolutionLoss = $this->baselineZeroFraction <= self::RESOLUTION_BASELINE_MAX
                && $recent >= max(0.5, $this->baselineZeroFraction + self::RESOLUTION_JUMP);
            if ($resolutionLoss) {
                $active[] = new AnalyticalFinding(
                    detector: 'health', finding: 'resolution_loss', state: FindingState::PENDING,
                    certainty: 1.0, strength: min(1.0, (float)round($recent, 2)),
                    evidence: [new Evidence(
                        Feature::RAW, (float)round($recent, 2),
                        (float)round($this->baselineZeroFraction, 2),
                        (float)round($this->baselineZeroFraction + self::RESOLUTION_JUMP, 2),
                    )],
                    severity: 1, datetime: $datetime, conditionActive: true,
                );
            }
        }
        $this->resolutionLossActive = $resolutionLoss;

        return $active;
    }

    /**
     * The measurement limit the signal is currently saturated at, or null.
     */
    private function saturatedLimit(float $raw): ?float
    {
        if (count($this->recentValues) < $this->saturationCount) {
            return null;
        }

        foreach (['upper' => $this->upperLimit, 'lower' => $this->lowerLimit] as $limit) {
            if ($limit === null) {
                continue;
            }
            $tolerance = abs($limit) * self::SATURATION_TOLERANCE_REL + 1e-9;
            $atLimit = count(array_filter(
                $this->recentValues,
                fn(float $v) => abs($v - $limit) <= $tolerance,
            ));
            if ($atLimit >= $this->saturationCount) {
                return $limit;
            }
        }

        return null;
    }

    public function getState(): array
    {
        return [
            'prevDatetime' => $this->prevDatetime,
            'recentValues' => $this->recentValues,
            'prevRaw' => $this->prevRaw,
            'recentDeltas' => $this->recentDeltas,
            'deltaCount' => $this->deltaCount,
            'baselineZeroFraction' => $this->baselineZeroFraction,
            'resolutionLossActive' => $this->resolutionLossActive,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->prevDatetime = $state['prevDatetime'] ?? null;
        $this->recentValues = $state['recentValues'] ?? [];
        $this->prevRaw = $state['prevRaw'] ?? null;
        $this->recentDeltas = $state['recentDeltas'] ?? [];
        $this->deltaCount = $state['deltaCount'] ?? 0;
        $this->baselineZeroFraction = $state['baselineZeroFraction'] ?? null;
        $this->resolutionLossActive = $state['resolutionLossActive'] ?? false;
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
