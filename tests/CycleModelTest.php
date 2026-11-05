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

use EdgeTelemetrics\AdvancedAnalytics\Detector\DriftDetector;
use EdgeTelemetrics\AdvancedAnalytics\Features\CycleModel;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Features\LevelSignal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CycleModelTest extends TestCase
{
    private const string START = '2026-09-20 00:00:00';
    private const int PERIOD = 7200;
    private const float AMPLITUDE = 3.0;

    private function base(int $index): float
    {
        return (float)(new \DateTimeImmutable(self::START))->getTimestamp()
             + $index * 60.0;
    }

    /**
     * @return array<int, float>
     */
    private function cycle(int $count, float $amplitude = self::AMPLITUDE, float $offset = 0.0): array
    {
        $values = [];
        for ($i = 0; $i < $count; $i++) {
            $phase = 2 * M_PI * ($i * 60 / self::PERIOD);
            $values[] = 5.0 + $amplitude * sin($phase) + $offset;
        }
        return $values;
    }

    private function learn(CycleModel $model, array $values): void
    {
        foreach ($values as $index => $value) {
            $model->observe($this->base($index), $value);
        }
    }

    #[Test]
    public function learnsPeriodFromRepeatedCycle(): void
    {
        $model = new CycleModel();
        $this->learn($model, $this->cycle(60 * 30));

        self::assertTrue($model->isReady());
        self::assertEqualsWithDelta(self::PERIOD, (float)$model->periodSeconds(), self::PERIOD * 0.2);
        self::assertGreaterThanOrEqual(2, $model->cycleCount());
    }

    #[Test]
    public function staysUnreadyBeforeEnoughCycles(): void
    {
        $model = new CycleModel();
        $this->learn($model, $this->cycle(60 * 3));

        self::assertFalse($model->isReady());
        self::assertNull($model->residual($this->base(0), 5.0));
        self::assertNull($model->phase($this->base(0)));
    }

    #[Test]
    public function residualIsNearZeroOnTheLearnedCycle(): void
    {
        $model = new CycleModel();
        $values = $this->cycle(60 * 30);
        $this->learn($model, $values);

        $errors = [];
        foreach (array_slice($values, -200) as $offset => $value) {
            $index = count($values) - 200 + $offset;
            $residual = $model->residual($this->base($index), $value);
            if ($residual !== null) {
                $errors[] = abs($residual);
            }
        }

        self::assertNotEmpty($errors);
        $mean = array_sum($errors) / count($errors);
        self::assertLessThan(self::AMPLITUDE * 0.25, $mean, 'Phase model should explain most of the cycle');
    }

    #[Test]
    public function residualGrowsWhenTheLevelShifts(): void
    {
        $model = new CycleModel();
        $this->learn($model, $this->cycle(60 * 30));

        $baseline = [];
        foreach (array_slice($this->cycle(20), 0, 20) as $i => $value) {
            $ts = $this->base(60 * 30 + $i);
            $r = $model->residual($ts, $value);
            if ($r !== null) {
                $baseline[] = abs($r);
            }
        }

        $shifted = [];
        foreach (array_slice($this->cycle(20, self::AMPLITUDE, 5.0), 0, 20) as $i => $value) {
            $ts = $this->base(60 * 30 + $i);
            $r = $model->residual($ts, $value);
            if ($r !== null) {
                $shifted[] = abs($r);
            }
        }

        self::assertNotEmpty($baseline, 'Future samples must still resolve against the learned profile');
        self::assertNotEmpty($shifted);
        self::assertGreaterThan(
            array_sum($baseline) / count($baseline) + 1.0,
            array_sum($shifted) / count($shifted),
        );
    }

    #[Test]
    public function largeGapInvalidatesTheModel(): void
    {
        $model = new CycleModel();
        $this->learn($model, $this->cycle(60 * 30));
        self::assertTrue($model->isReady());

        $model->observe($this->base(60 * 30) + 7200.0, 5.0);

        self::assertFalse($model->isReady(), 'A gap means the historical cycle is no longer trustworthy');
    }

    #[Test]
    public function rejectsOutOfOrderTimestamps(): void
    {
        $model = new CycleModel();
        $model->observe(1000.0, 5.0);

        $this->expectException(\RuntimeException::class);
        $model->observe(900.0, 5.0);
    }

    #[Test]
    public function stateRoundTrips(): void
    {
        $model = new CycleModel();
        $this->learn($model, $this->cycle(60 * 30));

        $restored = new CycleModel();
        $restored->restoreState($model->getState());

        self::assertTrue($restored->isReady());
        self::assertEqualsWithDelta(
            (float)$model->periodSeconds(),
            (float)$restored->periodSeconds(),
            0.001,
        );
    }

    #[Test]
    public function levelSignalPrefersResidualAndFallsBackToRaw(): void
    {
        $withResidual = new FeatureVector([
            'raw' => 12.0,
            'mean24h' => 5.0,
            'stddev24h' => 1.0,
            'residual' => 2.5,
            'residual_scale' => 0.5,
        ]);
        $signal = LevelSignal::fromVector($withResidual);
        self::assertNotNull($signal);
        self::assertTrue($signal->residualMode);
        self::assertSame(2.5, $signal->value);
        self::assertSame(0.0, $signal->mean);
        self::assertSame(0.5, $signal->stdDev);
        self::assertSame(Feature::RESIDUAL, $signal->feature);

        $rawOnly = new FeatureVector(['raw' => 12.0, 'mean24h' => 5.0, 'stddev24h' => 1.0]);
        $fallback = LevelSignal::fromVector($rawOnly);
        self::assertNotNull($fallback);
        self::assertFalse($fallback->residualMode);
        self::assertSame(12.0, $fallback->value);
        self::assertSame(5.0, $fallback->mean);
    }

    #[Test]
    public function driftUsesResidualUnitsWhenModelIsAttached(): void
    {
        $detector = new DriftDetector();

        $raw = new FeatureVector([
            'raw' => 12.0, 'mean' => 12.0, 'mean24h' => 5.0, 'stddev24h' => 1.0,
            'datetime' => '2026-09-23 12:00:00',
        ]);
        $residual = new FeatureVector([
            'raw' => 12.0, 'mean' => 12.0, 'mean24h' => 5.0, 'stddev24h' => 1.0,
            'residual' => 0.2, 'residual_scale' => 0.5,
            'datetime' => '2026-09-23 12:00:00',
        ]);

        $rawFindings = $detector->process($raw);
        $residualFindings = $detector->process($residual);

        self::assertNotEmpty($rawFindings, 'A 140% raw-level deviation is drift');
        self::assertEmpty($residualFindings, '0.4 residual sigmas is not drift');
        self::assertSame('raw_level', $rawFindings[0]->getEvidence()[0]->getContext()['signal']);
        self::assertSame(Feature::MEAN, $rawFindings[0]->getEvidence()[0]->getFeature());
    }

    #[Test]
    public function driftStillFiresWhenTheResidualItselfIsOutOfFamily(): void
    {
        $detector = new DriftDetector();

        $findings = $detector->process(new FeatureVector([
            'raw' => 12.0, 'mean' => 12.0, 'mean24h' => 5.0, 'stddev24h' => 1.0,
            'residual' => 4.0, 'residual_scale' => 0.5,
            'datetime' => '2026-09-23 12:00:00',
        ]));

        self::assertNotEmpty($findings, '8 residual sigmas is drift however it arrived');
        self::assertSame(Feature::RESIDUAL, $findings[0]->getEvidence()[0]->getFeature());
        self::assertSame('phase_residual', $findings[0]->getEvidence()[0]->getContext()['signal']);
    }
}
