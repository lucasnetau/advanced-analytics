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

use EdgeTelemetrics\AdvancedAnalytics\Detector\StateTimingDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\DataSource;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\SamplingType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StateTimingDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function makeMeasurements(array $values, int $sensorId = 1, string $startTime = '2025-01-01T00:00:00Z'): array
    {
        $measurements = [];
        $base = new \DateTimeImmutable($startTime);
        foreach ($values as $i => $value) {
            $measurements[] = [
                'sensor_id' => $sensorId,
                'datetime' => $base->modify("+{$i} minutes")->format('Y-m-d\TH:i:s\Z'),
                'value' => $value,
            ];
        }
        return $measurements;
    }

    #[Test]
    public function supportsBinaryEnumeratedAndCategoricalOnly(): void
    {
        $base = fn(ParameterType $type, ValueDomain $domain) => new ParameterDefinition(
            type: $type, dataSource: DataSource::Online, samplingType: SamplingType::Periodic, valueDomain: $domain,
        );

        $this->assertTrue(StateTimingDetector::supports($base(ParameterType::Binary, ValueDomain::Boolean)));
        $this->assertTrue(StateTimingDetector::supports($base(ParameterType::Enumerated, ValueDomain::Category)));
        $this->assertTrue(StateTimingDetector::supports($base(ParameterType::Categorical, ValueDomain::Category)));
        $this->assertFalse(StateTimingDetector::supports($base(ParameterType::Continuous, ValueDomain::Numeric)));
        $this->assertFalse(StateTimingDetector::supports($base(ParameterType::Discrete, ValueDomain::Numeric)));
    }

    #[Test]
    public function detectsStateTimeout(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StateTimingDetector(maxStateDuration: 3600.0);

        // 65 samples of state 1.0 at 1-minute intervals → 64 minutes in state
        $values = array_fill(0, 65, 1.0);
        $findings = self::feedMeasurements($calc, $detector, self::makeMeasurements($values));

        $finding = self::assertFinding($findings, 'state_timeout:pending');
        $this->assertSame(1, $finding->getSeverity()); // 3840s < 2 × 3600s
        $this->assertGreaterThan(3600.0, $finding->getEvidence()[0]->getObserved());
    }

    #[Test]
    public function doesNotFireStateTimeoutBelowLimit(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StateTimingDetector(maxStateDuration: 3600.0);

        $values = array_fill(0, 30, 1.0);
        $findings = self::feedMeasurements($calc, $detector, self::makeMeasurements($values));

        self::assertNoFinding($findings, 'state_timeout:pending');
    }

    #[Test]
    public function detectsRapidTransitions(): void
    {
        $calc = new FeatureCalculator();
        $detector = new StateTimingDetector(maxTransitionsPerHour: 12.0);
        $base = new \DateTimeImmutable('2025-01-01T00:00:00Z');

        // Alternating states: one transition per minute escalates severity as
        // the transitions/hour rate grows past 2 × threshold
        $found = false;
        $maxSeverity = 0;
        $observed = 0.0;
        for ($i = 0; $i < 30; $i++) {
            $features = $calc->compute($i % 2 === 0 ? 1.0 : 0.0);
            $features['sensor_id'] = 1;
            $features['datetime'] = $base->modify("+{$i} minutes")->format('Y-m-d\TH:i:s\Z');
            foreach ($detector->process(new FeatureVector($features)) as $f) {
                if ($f->getFinding() === 'rapid_transitions') {
                    $found = true;
                    $maxSeverity = max($maxSeverity, $f->getSeverity());
                    $observed = $f->getEvidence()[0]->getObserved();
                }
            }
        }

        $this->assertTrue($found, 'rapid_transitions finding not triggered');
        $this->assertSame(2, $maxSeverity, 'severity should escalate to 2 above 2 × threshold');
        $this->assertGreaterThan(12.0, $observed);
    }

    #[Test]
    public function survivesSerializeRestore(): void
    {
        $detector = new StateTimingDetector();
        $state = $detector->getState();

        $restored = new StateTimingDetector();
        $restored->restoreState($state);

        $this->assertSame($state, $restored->getState());
    }
}
