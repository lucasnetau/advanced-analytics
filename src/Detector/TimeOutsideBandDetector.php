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
use function min;
use function round;

/**
 * Time outside band detector — measures duration a parameter remains outside its operating band.
 *
 * Upper and lower excursions are tracked as independent episodes: re-entering
 * the band resets that side's timer, so a later excursion can never inherit the
 * duration or severity of an earlier unrelated one. Limits are nullable, so a
 * one-sided band (e.g. upper-only fridge limit) is expressible.
 *
 * Severity increases with the duration of the current episode.
 */
class TimeOutsideBandDetector implements DetectorInterface
{
    use TracksFindings;

    const float DEFAULT_DURATION_WARNING = 300.0;
    const float DEFAULT_DURATION_CRITICAL = 1800.0;

    protected ?float $lowerLimit;
    protected ?float $upperLimit;
    protected float $durationWarning;
    protected float $durationCritical;

    protected ?string $upperStart = null;
    protected ?float $upperValue = null;
    protected ?string $lowerStart = null;
    protected ?float $lowerValue = null;

    /** @var string|null legacy single-excursion start, side unknown until the next value */
    protected ?string $legacyExceedStart = null;

    public function __construct(
        ?float $lowerLimit,
        ?float $upperLimit,
        float $durationWarning = self::DEFAULT_DURATION_WARNING,
        float $durationCritical = self::DEFAULT_DURATION_CRITICAL,
    ) {
        $this->lowerLimit = $lowerLimit;
        $this->upperLimit = $upperLimit;
        $this->durationWarning = $durationWarning;
        $this->durationCritical = $durationCritical;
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
        $active = $this->detect($features);
        $datetime = $features->getDatetime();

        return $this->advanceFindings($active, 'time_outside_band', ['band_exceeded'], $datetime);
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

        $below = $this->lowerLimit !== null && $raw < $this->lowerLimit;
        $above = $this->upperLimit !== null && $raw > $this->upperLimit;

        if (!$below && !$above) {
        $this->upperStart = null;
        $this->upperValue = null;
        $this->lowerStart = null;
        $this->lowerValue = null;
        $this->legacyExceedStart = null;
        return [];
        }

        $side = $below ? 'lower' : 'upper';
        $limit = $below ? $this->lowerLimit : $this->upperLimit;

        if ($below) {
            $this->upperStart = null;
            $this->upperValue = null;
            $this->lowerStart ??= $this->adoptLegacyStart($datetime);
            $this->lowerValue ??= $raw;
        } else {
            $this->lowerStart = null;
            $this->lowerValue = null;
            $this->upperStart ??= $this->adoptLegacyStart($datetime);
            $this->upperValue ??= $raw;
        }

        $start = $below ? $this->lowerStart : $this->upperStart;
        $duration = $this->elapsedSeconds((string)$start, $datetime);

        $severity = 0;
        if ($duration > $this->durationCritical) {
            $severity = 2;
        } elseif ($duration > $this->durationWarning) {
            $severity = 1;
        }

        return [new AnalyticalFinding(
            detector: 'time_outside_band',
            finding: 'band_exceeded',
            state: FindingState::PENDING,
            certainty: 1.0,
            strength: min(1.0, (float)round($duration / $this->durationCritical, 2)),
            evidence: [
                new Evidence(Feature::RAW, $raw, $limit, $limit, context: [
                    'side' => $side,
                    'duration_s' => $duration,
                    'exceedance' => round(abs($raw - (float)$limit), 6),
                ]),
            ],
            severity: $severity,
            datetime: $datetime,
            conditionActive: true,
        )];
    }

    private function adoptLegacyStart(string $datetime): string
    {
        if ($this->legacyExceedStart !== null) {
            $start = $this->legacyExceedStart;
            $this->legacyExceedStart = null;
            return $start;
        }
        return $datetime;
    }

    private function elapsedSeconds(string $start, string $end): float
    {
        return (float)(new \DateTimeImmutable($end))->format('U.u')
             - (float)(new \DateTimeImmutable($start))->format('U.u');
    }

    public function getState(): array
    {
        return [
            'upperStart' => $this->upperStart,
            'upperValue' => $this->upperValue,
            'lowerStart' => $this->lowerStart,
            'lowerValue' => $this->lowerValue,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->upperStart = $state['upperStart'] ?? null;
        $this->upperValue = $state['upperValue'] ?? null;
        $this->lowerStart = $state['lowerStart'] ?? null;
        $this->lowerValue = $state['lowerValue'] ?? null;
        $this->legacyExceedStart = null;

        if ($this->upperStart === null && $this->lowerStart === null && isset($state['exceedStart'])) {
            $this->legacyExceedStart = (string)$state['exceedStart'];
        }

        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
