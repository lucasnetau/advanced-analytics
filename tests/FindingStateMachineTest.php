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

use EdgeTelemetrics\AdvancedAnalytics\Detector\DetectorInterface;
use EdgeTelemetrics\AdvancedAnalytics\Detector\TracksFindings;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\DataSource;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\SamplingType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the full FindingStateMachine progression through TracksFindings.
 *
 * PENDING (eval 1) → ACTIVE (eval 4) → CONFIRMED (eval 14) → RECOVERING (condition inactive)
 * → CLEARED (eval 17).
 */
class FindingStateMachineTest extends TestCase
{
    public function testFullProgressionPendingToConfirmedToCleared(): void
    {
        $detector = new AlwaysActiveDetector();
        $param = new ParameterDefinition(
            type: ParameterType::Continuous,
            dataSource: DataSource::Online,
            samplingType: SamplingType::Periodic,
            valueDomain: ValueDomain::Numeric,
        );

        $this->assertTrue(AlwaysActiveDetector::supports($param));

        $states = [];
        $baseTime = '2026-01-01T00:00:00+00:00';

        for ($i = 0; $i < 20; $i++) {
            $features = new FeatureVector([
                'sensor_id' => 1,
                'datetime' => date('c', strtotime($baseTime) + $i * 60),
                'raw' => 42.0,
            ]);

            $findings = $detector->process($features);
            foreach ($findings as $f) {
                $states[] = $f->getState()->value;
            }
        }

        // After 13 active evaluations: PENDING (eval 1), ACTIVE (eval 4), CONFIRMED (eval 14)
        $this->assertContains('pending', $states, 'Should reach PENDING');
        $this->assertContains('active', $states, 'Should reach ACTIVE');
        $this->assertContains('confirmed', $states, 'Should reach CONFIRMED');

        // Now make condition inactive — should transition to RECOVERING then CLEARED
        $detector->setActive(false);

        for ($i = 20; $i < 25; $i++) {
            $features = new FeatureVector([
                'sensor_id' => 1,
                'datetime' => date('c', strtotime($baseTime) + $i * 60),
                'raw' => 42.0,
            ]);

            $findings = $detector->process($features);
            foreach ($findings as $f) {
                $states[] = $f->getState()->value;
            }
        }

        $this->assertContains('recovering', $states, 'Should reach RECOVERING after condition clears');
        $this->assertContains('cleared', $states, 'Should reach CLEARED');
    }

    public function testStatePreservationAcrossSerializeRestore(): void
    {
        $detector = new AlwaysActiveDetector();

        for ($i = 0; $i < 5; $i++) {
            $features = new FeatureVector([
                'sensor_id' => 1,
                'datetime' => date('c', strtotime('2026-01-01T00:00:00+00:00') + $i * 60),
                'raw' => 42.0,
            ]);
            $detector->process($features);
        }

        // Should be in ACTIVE state (eval 4)
        $state = $detector->getState();
        $this->assertSame('active', $state['findingState']['findingStates']['stub:test'] ?? null);

        // Serialize and restore
        $serialized = $detector->getState();
        $restored = new AlwaysActiveDetector();
        $restored->restoreState($serialized);

        $restoredState = $restored->getState();
        $this->assertSame(
            $state['findingState']['findingStates'],
            $restoredState['findingState']['findingStates'],
            'Finding states should survive serialize/restore',
        );
    }

    public function testSpikeClearedTransition(): void
    {
        // SpikeDetector migrated to TracksFindings should now emit CLEARED
        // on the evaluation after a spike is confirmed
        $spike = new \EdgeTelemetrics\AdvancedAnalytics\Detector\SpikeDetector();

        // Feed stable values to fill buffer
        for ($i = 0; $i < 10; $i++) {
            $features = new FeatureVector([
                'sensor_id' => 1,
                'datetime' => date('c', strtotime('2026-01-01T00:00:00+00:00') + $i * 60),
                'raw' => 10.0,
                'derivative' => 0.0,
            ]);
            $spike->process($features);
        }

        // Feed a spike
        $features = new FeatureVector([
            'sensor_id' => 1,
            'datetime' => date('c', strtotime('2026-01-01T00:10:00+00:00')),
            'raw' => 100.0,
            'derivative' => 90.0,
        ]);
        $spike->process($features);

        // Feed reversion — should confirm spike and emit PENDING
        $features = new FeatureVector([
            'sensor_id' => 1,
            'datetime' => date('c', strtotime('2026-01-01T00:11:00+00:00')),
            'raw' => 10.0,
            'derivative' => -90.0,
        ]);
        $findings = $spike->process($features);

        $this->assertCount(1, $findings);
        $this->assertSame('pending', $findings[0]->getState()->value);

        // Next evaluation — no spike, should emit CLEARED
        $features = new FeatureVector([
            'sensor_id' => 1,
            'datetime' => date('c', strtotime('2026-01-01T00:12:00+00:00')),
            'raw' => 10.0,
            'derivative' => 0.0,
        ]);
        $findings = $spike->process($features);

        $this->assertCount(1, $findings, 'Should emit CLEARED on next evaluation after spike');
        $this->assertSame('cleared', $findings[0]->getState()->value);
    }
}

/**
 * Stub detector that always reports a condition as active (or inactive).
 * Uses TracksFindings to exercise the full state machine.
 */
class AlwaysActiveDetector implements DetectorInterface
{
    use TracksFindings;

    private bool $active = true;

    public function setActive(bool $active): void
    {
        $this->active = $active;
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
        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $active = [];
        $datetime = $features->getDatetime();

        if ($this->active) {
            $active[] = new AnalyticalFinding(
                detector: 'stub',
                finding: 'test',
                state: FindingState::PENDING,
                certainty: 1.0,
                strength: 0.5,
                evidence: [],
                severity: 1,
                datetime: $datetime,
                conditionActive: true,
            );
        }

        return $this->advanceFindings($active, 'stub', ['test'], $datetime);
    }

    public function getState(): array
    {
        return ['findingState' => $this->findingStateToArray()];
    }

    public function restoreState(array $state): void
    {
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
