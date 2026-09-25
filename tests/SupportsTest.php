<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Tests;

use EdgeTelemetrics\AdvancedAnalytics\Detector\CUSUMDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\CycleDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\DriftDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\EWMADetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\ForecastResidualDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\NelsonRulesDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\NoiseDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\SeasonalDeviationDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\SensorHealthDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\SpikeDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\StepDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\TrendDetector;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\DataSource;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\SamplingType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SupportsTest extends TestCase
{
    private const STATISTICAL_DETECTORS = [
        NelsonRulesDetector::class,
        EWMADetector::class,
        CUSUMDetector::class,
        TrendDetector::class,
        SpikeDetector::class,
        DriftDetector::class,
        StepDetector::class,
        NoiseDetector::class,
        ForecastResidualDetector::class,
        CycleDetector::class,
        SeasonalDeviationDetector::class,
    ];

    public static function supportedParameters(): array
    {
        return [
            'continuous numeric' => [
                new ParameterDefinition(
                    type: ParameterType::Continuous,
                    dataSource: DataSource::Online,
                    samplingType: SamplingType::Periodic,
                    valueDomain: ValueDomain::Numeric,
                ),
            ],
            'continuous percentage' => [
                new ParameterDefinition(
                    type: ParameterType::Continuous,
                    dataSource: DataSource::Online,
                    samplingType: SamplingType::Streaming,
                    valueDomain: ValueDomain::Percentage,
                ),
            ],
            'discrete numeric' => [
                new ParameterDefinition(
                    type: ParameterType::Discrete,
                    dataSource: DataSource::Online,
                    samplingType: SamplingType::Periodic,
                    valueDomain: ValueDomain::Numeric,
                ),
            ],
            'discrete percentage' => [
                new ParameterDefinition(
                    type: ParameterType::Discrete,
                    dataSource: DataSource::Calculated,
                    samplingType: SamplingType::EventDriven,
                    valueDomain: ValueDomain::Percentage,
                ),
            ],
        ];
    }

    public static function unsupportedParameters(): array
    {
        return [
            'binary boolean' => [
                new ParameterDefinition(
                    type: ParameterType::Binary,
                    dataSource: DataSource::Online,
                    samplingType: SamplingType::Periodic,
                    valueDomain: ValueDomain::Boolean,
                ),
            ],
            'categorical category' => [
                new ParameterDefinition(
                    type: ParameterType::Categorical,
                    dataSource: DataSource::Manual,
                    samplingType: SamplingType::OnDemand,
                    valueDomain: ValueDomain::Category,
                ),
            ],
            'enumerated percentage' => [
                new ParameterDefinition(
                    type: ParameterType::Enumerated,
                    dataSource: DataSource::Online,
                    samplingType: SamplingType::Periodic,
                    valueDomain: ValueDomain::Percentage,
                ),
            ],
            'continuous timestamp' => [
                new ParameterDefinition(
                    type: ParameterType::Continuous,
                    dataSource: DataSource::Online,
                    samplingType: SamplingType::Periodic,
                    valueDomain: ValueDomain::Timestamp,
                ),
            ],
        ];
    }

    #[DataProvider('supportedParameters')]
    public function testStatisticalDetectorsSupport(ParameterDefinition $param): void
    {
        foreach (self::STATISTICAL_DETECTORS as $detectorClass) {
            $this->assertTrue(
                $detectorClass::supports($param),
                "{$detectorClass} should support " . $this->paramLabel($param),
            );
        }
    }

    #[DataProvider('unsupportedParameters')]
    public function testStatisticalDetectorsReject(ParameterDefinition $param): void
    {
        foreach (self::STATISTICAL_DETECTORS as $detectorClass) {
            $this->assertFalse(
                $detectorClass::supports($param),
                "{$detectorClass} should not support " . $this->paramLabel($param),
            );
        }
    }

    #[DataProvider('supportedParameters')]
    #[DataProvider('unsupportedParameters')]
    public function testSensorHealthSupportsEverything(ParameterDefinition $param): void
    {
        $this->assertTrue(
            SensorHealthDetector::supports($param),
            'SensorHealthDetector should support all parameter types',
        );
    }

    private function paramLabel(ParameterDefinition $param): string
    {
        return "{$param->type->value}/{$param->valueDomain->value}";
    }
}
