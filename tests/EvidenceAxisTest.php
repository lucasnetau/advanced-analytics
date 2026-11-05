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

use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\Consensus;
use EdgeTelemetrics\AdvancedAnalytics\Finding\EvidenceAxis;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class EvidenceAxisTest extends TestCase
{
    private function finding(string $detector, string $name, FindingState $state = FindingState::ACTIVE): AnalyticalFinding
    {
        return new AnalyticalFinding(
            detector: $detector,
            finding: $name,
            state: $state,
            datetime: '2026-09-23 22:50:00',
        );
    }

    #[Test]
    public function levelDetectorsShareOneAxis(): void
    {
        $level = ['trending_up', 'forecast_deviation_high', 'ewma_high', 'positive_cusum', 'rule2', 'step_increase'];

        foreach ($level as $name) {
            self::assertSame(
                EvidenceAxis::LEVEL,
                EvidenceAxis::forFinding($name),
                "{$name} reads the same level series",
            );
        }
    }

    #[Test]
    public function directionIsReflectedInTheCluster(): void
    {
        self::assertSame('temperature_level_shift_rising', EvidenceAxis::clusterFor('trending_up'));
        self::assertSame('temperature_level_shift_falling', EvidenceAxis::clusterFor('forecast_deviation_low'));
        self::assertSame('sensor_health', EvidenceAxis::clusterFor('sample_gap'));
        self::assertNull(EvidenceAxis::clusterFor('something_new'));
    }

    #[Test]
    public function manyLevelDetectorsDoNotCountAsIndependentConfirmation(): void
    {
        $findings = [
            $this->finding('trend', 'trending_up'),
            $this->finding('forecast', 'forecast_deviation_high'),
            $this->finding('ewma', 'ewma_high'),
            $this->finding('cusum', 'positive_cusum'),
        ];

        $result = Consensus::evaluate($findings);

        self::assertSame(4, $result['findings']);
        self::assertSame(1, $result['independent'], 'One rise is one line of evidence, not four');
        self::assertFalse($result['met']);
        self::assertSame([EvidenceAxis::LEVEL->value], $result['axes']);
    }

    #[Test]
    public function anIndependentAxisSatisfiesQuorum(): void
    {
        $result = Consensus::evaluate([
            $this->finding('trend', 'trending_up'),
            $this->finding('rate_of_change', 'rapid_change'),
        ]);

        self::assertTrue($result['met']);
        self::assertSame(2, $result['independent']);
        self::assertContains(EvidenceAxis::RATE->value, $result['axes']);
    }

    #[Test]
    public function pendingFindingsDoNotCountTowardsActiveQuorum(): void
    {
        $result = Consensus::evaluate([
            $this->finding('trend', 'trending_up', FindingState::PENDING),
            $this->finding('rate_of_change', 'rapid_change', FindingState::PENDING),
        ], FindingState::ACTIVE);

        self::assertSame(0, $result['findings']);
        self::assertFalse($result['met']);
    }

    #[Test]
    public function detectorsStampTheirAxisOnEmittedFindings(): void
    {
        $detector = new \EdgeTelemetrics\AdvancedAnalytics\Detector\TrendDetector();

        $findings = [];
        for ($i = 0; $i < 5; $i++) {
            $findings = array_merge($findings, $detector->process(new \EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector([
                'raw' => 10.0 + $i * 0.2,
                'regression_slope' => 0.2,
                'regression_r2' => 0.9,
                'stddev' => 1.0,
                'direction' => 1,
                'datetime' => sprintf('2026-09-23 12:%02d:00', $i),
            ])));
        }

        self::assertNotEmpty($findings);
        self::assertSame(EvidenceAxis::LEVEL->value, $findings[0]->getContext()['evidence_axis']);
        self::assertSame('temperature_level_shift_rising', $findings[0]->getContext()['evidence_group']);
    }
}
