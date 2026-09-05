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

use EdgeTelemetrics\AdvancedAnalytics\Detector\EWMADetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\NelsonRulesDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class NelsonRulesDetectorTest extends TestCase
{
    use DetectorTestHelper;

    private static function loadCsvDataset(): array
    {
        $csvFile = __DIR__ . '/test_examples/nelson_rules_dataset.csv';

        if (!file_exists($csvFile)) {
            self::markTestSkipped("CSV dataset not found: {$csvFile}");
        }

        $rows = array_map(fn($line) => str_getcsv($line, escape: ""), file($csvFile));
        array_shift($rows); // remove header
        return $rows;
    }

    #[Test]
    public function allEightNelsonRulesTrigger(): void
    {
        $rows = self::loadCsvDataset();
        $calc = new FeatureCalculator();
        $detector = new NelsonRulesDetector();

        $expectedRules = ['rule1', 'rule2', 'rule3', 'rule4', 'rule5', 'rule6', 'rule7', 'rule8'];
        $triggered = [];

        foreach ($rows as $row) {
            $features = $calc->compute((float)$row[2]);
            $features['sensor_id'] = (int)$row[0];
            $features['datetime'] = $row[1];
            $vector = new \EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector($features);
            $findings = $detector->process($vector);

            foreach ($findings as $f) {
                if ($f->getState()->value === 'pending' && !in_array($f->getFinding(), $triggered, true)) {
                    $triggered[] = $f->getFinding();
                }
            }
        }

        foreach ($expectedRules as $rule) {
            $this->assertContains($rule, $triggered, "Nelson {$rule} was not triggered");
        }
    }

    #[Test]
    public function ewmaTriggersAlongsideNelson(): void
    {
        $rows = self::loadCsvDataset();
        $calc = new FeatureCalculator();
        $ewma = new EWMADetector();

        $found = false;

        foreach ($rows as $row) {
            $features = $calc->compute((float)$row[2]);
            $features['sensor_id'] = (int)$row[0];
            $features['datetime'] = $row[1];
            $vector = new \EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector($features);
            $findings = $ewma->process($vector);

            foreach ($findings as $f) {
                if (str_starts_with($f->getFinding(), 'ewma_') && $f->getState()->value === 'pending') {
                    $found = true;
                }
            }
        }

        $this->assertTrue($found, 'No EWMA finding triggered on Nelson dataset');
    }

    #[Test]
    public function nelsonRuleClearsAfterRecovery(): void
    {
        $measurements = [];
        $base = new \DateTimeImmutable('2025-06-01T00:00:00Z');
        $step = 0;

        $addPhase = function (int $count, float $center, float $noise) use (&$measurements, &$base, &$step) {
            for ($i = 0; $i < $count; $i++) {
                $step++;
                $jitter = $noise * (($step % 3 === 0) ? 0.5 : (($step % 3 === 1) ? -0.5 : 0.0));
                $measurements[] = [
                    'sensor_id' => 1,
                    'datetime' => $base->format('Y-m-d\TH:i:s\Z'),
                    'value' => round($center + $jitter, 4),
                ];
                $base = $base->modify('+1 minute');
            }
        };

        $addPhase(25, 20.0, 0.01);  // stable baseline
        $measurements[] = ['sensor_id' => 1, 'datetime' => $base->format('Y-m-d\TH:i:s\Z'), 'value' => 30.0]; // spike
        $base = $base->modify('+1 minute');
        $addPhase(10, 20.0, 0.01);  // recovery — rule1 should clear

        $calc = new FeatureCalculator();
        $detector = new NelsonRulesDetector();
        $findings = self::feedMeasurements($calc, $detector, $measurements);

        self::assertFinding($findings, 'rule1:pending');
        self::assertFinding($findings, 'rule1:cleared');
    }
}
