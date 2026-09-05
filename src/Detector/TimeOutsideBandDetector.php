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
 * Tracks elapsed time while RAW is outside [lowerLimit, upperLimit].
 * Severity increases with duration.
 */
class TimeOutsideBandDetector implements DetectorInterface
{
    use TracksFindings;

    const float DEFAULT_DURATION_WARNING = 300.0;
    const float DEFAULT_DURATION_CRITICAL = 1800.0;

    protected float $lowerLimit;
    protected float $upperLimit;
    protected float $durationWarning;
    protected float $durationCritical;

    protected ?string $exceedStart = null;
    protected ?float $exceedValue = null;

    public function __construct(
        float $lowerLimit,
        float $upperLimit,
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
        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $raw = (float)$raw;
        $datetime = $features->getDatetime();
        $active = [];

        $outside = $raw < $this->lowerLimit || $raw > $this->upperLimit;

        if ($outside) {
            if ($this->exceedStart === null) {
                $this->exceedStart = $datetime;
                $this->exceedValue = $raw;
            }

            $duration = $this->elapsedSeconds($this->exceedStart, $datetime);
            $limit = $raw < $this->lowerLimit ? $this->lowerLimit : $this->upperLimit;

            $severity = 0;
            if ($duration > $this->durationCritical) {
                $severity = 2;
            } elseif ($duration > $this->durationWarning) {
                $severity = 1;
            }

            $active[] = new AnalyticalFinding(
                detector: 'time_outside_band',
                finding: 'band_exceeded',
                state: FindingState::PENDING,
                certainty: 1.0,
                strength: min(1.0, (float)round($duration / $this->durationCritical, 2)),
                evidence: [
                    new Evidence(Feature::RAW, $raw, $limit, $limit),
                ],
                severity: $severity,
                datetime: $datetime,
                conditionActive: true,
            );
        }

        return $this->advanceFindings(
            $active,
            'time_outside_band',
            ['band_exceeded'],
            $datetime,
        );
    }

    private function elapsedSeconds(string $start, string $end): float
    {
        return (float)(new \DateTimeImmutable($end))->format('U.u')
             - (float)(new \DateTimeImmutable($start))->format('U.u');
    }

    public function getState(): array
    {
        return [
            'exceedStart' => $this->exceedStart,
            'exceedValue' => $this->exceedValue,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->exceedStart = $state['exceedStart'] ?? null;
        $this->exceedValue = $state['exceedValue'] ?? null;
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
