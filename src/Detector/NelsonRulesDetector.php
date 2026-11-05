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
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use EdgeTelemetrics\AdvancedAnalytics\Stats;
use function array_column;
use function array_slice;
use function count;

/**
 * Nelson Rules detector — applies all 8 Western Electric / Nelson rules.
 *
 * Maintains a circular buffer of recent readings for pattern detection.
 */
class NelsonRulesDetector implements DetectorInterface
{
    use TracksFindings;

    const array TRACKED = ['rule1', 'rule2', 'rule3', 'rule4', 'rule5', 'rule6', 'rule7', 'rule8'];

    /** @var array<int, array{raw: float, direction: int, datetime: string}> */
    protected array $readings = [];

    public static function requires(): array
    {
        return [Feature::RAW, Feature::DIRECTION, Feature::MEAN_24H, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        $direction = $features->getValue(Feature::DIRECTION);

        if ($raw === null || $direction === null) {
            return [];
        }

        $this->readings[] = [
            'raw' => (float)$raw,
            'direction' => (int)$direction,
            'datetime' => $features->getDatetime(),
        ];

        if (count($this->readings) > Stats::NELSON_WINDOW_SIZE) {
            $this->readings = array_slice($this->readings, -Stats::NELSON_WINDOW_SIZE);
        }

        if (count($this->readings) < Stats::NELSON_MIN_RULE1) {
            return [];
        }

        return $this->advanceFindings($this->detect($features), 'nelson', self::TRACKED, $features->getDatetime());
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
        $mean = $features->getValue(Feature::MEAN_24H);
        $stdDev = $features->getValue(Feature::STDDEV_24H);

        if ($mean === null || $stdDev === null) {
            return [];
        }

        $rawValues = array_column($this->readings, 'raw');
        $mean = (float)$mean;
        $stdDev = (float)$stdDev;
        $datetime = $features->getDatetime();

        $checks = [
            'rule1' => fn() => Stats::nelsonRule1($rawValues, $mean, $stdDev),
            'rule2' => fn() => Stats::nelsonRule2($rawValues, $mean),
            'rule3' => fn() => Stats::nelsonRule3($this->readings),
            'rule4' => fn() => Stats::nelsonRule4($rawValues),
            'rule5' => fn() => Stats::nelsonRule5($rawValues, $mean, $stdDev),
            'rule6' => fn() => Stats::nelsonRule6($rawValues, $mean, $stdDev),
            'rule7' => fn() => Stats::nelsonRule7($rawValues, $mean, $stdDev),
            'rule8' => fn() => Stats::nelsonRule8($rawValues, $mean, $stdDev),
        ];

        $active = [];
        foreach ($checks as $name => $check) {
            $result = $check();
            if ($result !== null) {
                $active[] = new AnalyticalFinding(
                    detector: 'nelson', finding: $name, state: FindingState::PENDING,
                    certainty: 1.0, strength: $result['strength'], evidence: $result['evidence'],
                    severity: $result['severity'], datetime: $datetime, conditionActive: true,
                );
            }
        }

        return $active;
    }

    public function getState(): array
    {
        return ['readings' => $this->readings, 'findingState' => $this->findingStateToArray()];
    }

    public function restoreState(array $state): void
    {
        $this->readings = $state['readings'] ?? [];
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
