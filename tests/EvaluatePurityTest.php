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
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Replay\ReplayRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * evaluate() is a read-only view of the detector; only process() may advance
 * internal state. Enforced for every detector so replay stays trustworthy.
 */
class EvaluatePurityTest extends TestCase
{
    public static function detectors(): array
    {
        $cases = [];
        foreach (ReplayRunner::defaultDetectors() as $detector) {
            $name = (new \ReflectionClass($detector))->getShortName();
            $cases[$name] = [$detector];
        }
        return $cases;
    }

    /**
     * @return array<int, FeatureVector>
     */
    private function cyclicVectors(int $count = 40): array
    {
        $calc = new FeatureCalculator();
        $vectors = [];
        $base = new \DateTimeImmutable('2026-09-23T00:00:00Z');

        for ($i = 0; $i < $count; $i++) {
            $value = 10.0 + 3.0 * sin($i / 3.0) + 0.1 * ($i % 5);
            $features = $calc->compute($value);
            $features['sensor_id'] = 'purity';
            $features['datetime'] = $base->modify('+' . ($i * 60) . ' seconds')->format('Y-m-d\TH:i:s\Z');
            $vectors[] = new \EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector($features);
        }

        return $vectors;
    }

    #[DataProvider('detectors')]
    public function testRepeatedEvaluateProducesIdenticalOutput(DetectorInterface $detector): void
    {
        $vectors = $this->cyclicVectors();

        foreach ($vectors as $vector) {
            $first = array_map(fn($f) => $f->toArray(), $detector->evaluate($vector));
            $second = array_map(fn($f) => $f->toArray(), $detector->evaluate($vector));
            self::assertSame($first, $second, 'evaluate() must be deterministic for the same vector');
        }
    }

    #[DataProvider('detectors')]
    public function testEvaluateDoesNotMutateDetectorState(DetectorInterface $detector): void
    {
        $vectors = $this->cyclicVectors();

        foreach ($vectors as $vector) {
            $detector->evaluate($vector);
        }

        $afterEvaluate = $detector->getState();

        foreach ($vectors as $vector) {
            $detector->process($vector);
        }
        $afterProcess = $detector->getState();

        $reference = new (get_class($detector))(...$this->constructorArgs(get_class($detector)));
        foreach ($vectors as $vector) {
            $reference->process($vector);
        }

        self::assertSame(
            $reference->getState(),
            $afterProcess,
            'process() path must be unaffected by prior evaluate() calls',
        );
        self::assertNotSame([], $afterEvaluate, 'State capture should be serialisable');
    }

    /**
     * @return array<int, mixed>
     */
    private function constructorArgs(string $class): array
    {
        return match ($class) {
            'EdgeTelemetrics\AdvancedAnalytics\Detector\TimeOutsideBandDetector',
            'EdgeTelemetrics\AdvancedAnalytics\Detector\RecoveryDetector' => [2.0, 8.0],
            default => [],
        };
    }
}
