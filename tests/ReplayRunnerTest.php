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

use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Replay\ReplayManifest;
use EdgeTelemetrics\AdvancedAnalytics\Replay\ReplayMetrics;
use EdgeTelemetrics\AdvancedAnalytics\Replay\ReplayRunner;
use PHPUnit\Framework\TestCase;

class ReplayRunnerTest extends TestCase
{
    private static function manifest(): ReplayManifest
    {
        return ReplayManifest::fromFile(__DIR__ . '/test_examples/fridge-real-failure.json');
    }

    public function testReadsEveryMeasurementRow(): void
    {
        $result = (new ReplayRunner(fn() => ReplayRunner::defaultDetectors()))->run(self::manifest());

        self::assertSame(7958, $result->getRowCount());
        self::assertSame('fridge-real-failure', $result->getSensorId());
        self::assertGreaterThan(0, count($result));
    }

    public function testReplayingTwiceProducesIdenticalTransitions(): void
    {
        $runner = new ReplayRunner(fn() => ReplayRunner::defaultDetectors());

        $first = $runner->run(self::manifest());
        $second = $runner->run(self::manifest());

        self::assertSame(
            $first->getTransitions(),
            $second->getTransitions(),
            'Replay must be deterministic across runs',
        );
    }

    public function testTransitionRecordCarriesSourceRowAndEvidence(): void
    {
        $result = (new ReplayRunner(fn() => [new \EdgeTelemetrics\AdvancedAnalytics\Detector\TrendDetector()]))
            ->run(self::manifest());

        $withEvidence = array_values(array_filter(
            $result->getTransitions(),
            fn(array $t) => $t['evidence'] !== [],
        ));

        self::assertNotEmpty($withEvidence);
        $first = $withEvidence[0];
        self::assertSame('fridge-real-failure', $first['sensor_id']);
        self::assertSame('trend', $first['detector']);
        self::assertIsInt($first['line']);
        self::assertGreaterThan(1, $first['line']);
        self::assertTrue(is_float($first['raw']) || is_int($first['raw']));
        self::assertArrayHasKey('feature', $first['evidence'][0]);
        self::assertArrayHasKey('severity', $first);
        self::assertArrayHasKey('strength', $first);
    }

    public function testRestartFromRowProducesIdenticalSubsequentTransitions(): void
    {
        $manifest = self::manifest();
        $reference = (new ReplayRunner(fn() => ReplayRunner::defaultDetectors(), 2000))->run($manifest);

        $checkpoint = 2;
        $cutLine = $reference->getStateSnapshots()[$checkpoint]['line'];

        $calculator = new FeatureCalculator();
        $detectors = ReplayRunner::defaultDetectors();
        ReplayRunner::restoreState($reference->getStateSnapshots()[$checkpoint], $calculator, $detectors);

        $runner = new ReplayRunner(fn() => []);
        $restarted = [];
        $resumed = false;
        foreach ($runner->readRows($manifest) as $row) {
            if (!$resumed && $row['line'] <= $cutLine) {
                continue;
            }
            $resumed = true;
            $vector = $runner->buildVector($calculator, $manifest, $row);
            foreach ($detectors as $detector) {
                foreach ($detector->process($vector) as $finding) {
                    $restarted[] = $finding->getDetector() . ':' . $finding->getFinding()
                        . ':' . $finding->getState()->value . '@' . $finding->getDatetime();
                }
            }
        }

        $expected = [];
        foreach ($reference->getTransitions() as $transition) {
            if ($transition['line'] > $cutLine) {
                $expected[] = $transition['key'] . ':' . $transition['state'] . '@' . $transition['datetime'];
            }
        }

        self::assertNotEmpty($expected);
        self::assertSame($expected, $restarted, 'Restarted replay must match uninterrupted replay');
    }

    public function testMetricsReportCandidateAndPromotionLatencySeparately(): void
    {
        $manifest = self::manifest();
        $result = (new ReplayRunner(fn() => ReplayRunner::defaultDetectors()))->run($manifest);
        $metrics = ReplayMetrics::compute($result, $manifest);

        // Reference targets from improvements.md §16.1, as upper bounds. The
        // causal-boundary change (spec §6) improved the candidate and actionable
        // milestones but pushed first-confirmed out by one sample (~60s) because
        // the pre-correction statistics included the observation being judged.
        self::assertLessThanOrEqual(65.0, $metrics['first_candidate']['seconds'], 'first high-side candidate');
        self::assertLessThanOrEqual(448.0, $metrics['first_actionable']['seconds'], 'first actionable state');
        self::assertLessThanOrEqual(1130.0, $metrics['first_confirmed']['seconds'], 'first confirmed state');
        self::assertLessThan(
            $metrics['first_confirmed']['seconds'],
            $metrics['first_actionable']['seconds'],
        );
        self::assertLessThan(
            $metrics['first_actionable']['seconds'],
            $metrics['first_candidate']['seconds'],
        );
    }

    public function testTransitionChurnStaysUnderRecordedCeiling(): void
    {
        $manifest = self::manifest();
        $result = (new ReplayRunner(fn() => ReplayRunner::defaultDetectors()))->run($manifest);
        $metrics = ReplayMetrics::compute($result, $manifest);

        // Pre-correction baseline was 8,946 transitions across 39 keys. Each
        // phase is expected to push this down, never up.
        self::assertLessThanOrEqual(8503, $metrics['transitions'], 'Transition churn must keep falling');
    }

    public function testPhaseModelCutsCyclicDriftChurnWithoutLosingTheFailure(): void
    {
        $manifest = self::manifest();
        $raw = ReplayMetrics::compute(
            (new ReplayRunner(fn() => ReplayRunner::defaultDetectors(), null, true, false))->run($manifest),
            $manifest,
        );
        $residual = ReplayMetrics::compute(
            (new ReplayRunner(fn() => ReplayRunner::defaultDetectors(), null, true, true))->run($manifest),
            $manifest,
        );

        self::assertLessThan(
            $raw['transitions_per_key']['drift:baseline_drifting'],
            $residual['transitions_per_key']['drift:baseline_drifting'],
            'Phase conditioning should cut level-shift churn on a cyclic signal',
        );
        self::assertLessThanOrEqual($raw['transitions'], $residual['transitions']);

        // The failure must still be caught, at the same speed.
        self::assertSame($raw['first_candidate']['seconds'], $residual['first_candidate']['seconds']);
        self::assertSame($raw['first_actionable']['seconds'], $residual['first_actionable']['seconds']);
        self::assertSame($raw['first_confirmed']['seconds'], $residual['first_confirmed']['seconds']);
    }

    public function testMetricsCountNormalWindowEpisodesSeparatelyFromFailureLatency(): void
    {
        $manifest = self::manifest();
        $result = (new ReplayRunner(fn() => ReplayRunner::defaultDetectors()))->run($manifest);
        $metrics = ReplayMetrics::compute($result, $manifest);

        self::assertTrue($manifest->labelsProvisional, 'Fridge normal windows are still provisional labels');
        self::assertNotEmpty($metrics['normal_window_episodes']);
        self::assertNotEmpty($metrics['clear_count']);
    }
}
