<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace EdgeTelemetrics\AdvancedAnalytics\Replay;

use Closure;
use DateTimeImmutable;
use EdgeTelemetrics\AdvancedAnalytics\Detector\DetectorInterface;
use EdgeTelemetrics\AdvancedAnalytics\Detector\CUSUMDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\CycleDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\DriftDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\EWMADetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\ForecastResidualDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\NelsonRulesDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\NoiseDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\OscillationDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\RateOfChangeDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\RecoveryDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\SeasonalDeviationDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\SensorHealthDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\SpikeDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\StabilityDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\StateTimingDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\StepDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\TimeOutsideBandDetector;
use EdgeTelemetrics\AdvancedAnalytics\Detector\TrendDetector;
use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Measurement;
use EdgeTelemetrics\AdvancedAnalytics\Features\CycleModel;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingPolicy;
use Generator;
use RuntimeException;

/**
 * Replays a timestamped CSV through the calculator and a detector set,
 * recording every lifecycle transition in emission order.
 *
 * Detectors are built from a factory so each run starts from clean state;
 * two runs over the same fixture produce identical transition records.
 */
final class ReplayRunner
{
    /**
     * @param Closure(): array<int, DetectorInterface> $detectorFactory
     * @param int|null $checkpointEvery record calculator+detector state every N rows (restart tests)
     * @param bool $timeMode use the canonical timestamp-aware API instead of legacy sample mode
     * @param bool $cycleModel attach a phase model so level detectors score the
     *                         phase-conditioned residual instead of raw temperature
     */
    public function __construct(
        private readonly Closure $detectorFactory,
        private readonly ?int $checkpointEvery = null,
        private readonly bool $timeMode = true,
        private readonly bool $cycleModel = false,
    ) {}

    /**
     * The full L1/L2 detector set for a numeric streaming sensor.
     *
     * With $timePolicy set, lifecycle promotion is wall-clock rather than
     * evaluation-count based, so 'active' means the same physical duration at
     * any sampling density.
     *
     * @return array<int, DetectorInterface>
     */
    public static function defaultDetectors(
        float $lowerLimit = 2.0,
        float $upperLimit = 8.0,
        ?FindingPolicy $timePolicy = null,
    ): array {
        $detectors = [
            new CUSUMDetector(),
            new CycleDetector(),
            new DriftDetector(),
            new EWMADetector(),
            new ForecastResidualDetector(),
            new NelsonRulesDetector(),
            new NoiseDetector(),
            new OscillationDetector(),
            new RateOfChangeDetector(),
            new RecoveryDetector($lowerLimit, $upperLimit),
            new SeasonalDeviationDetector(),
            new SensorHealthDetector(),
            new SpikeDetector(),
            new StabilityDetector(),
            new StateTimingDetector(),
            new StepDetector(),
            new TimeOutsideBandDetector($lowerLimit, $upperLimit),
            new TrendDetector(),
        ];

        if ($timePolicy !== null) {
            foreach ($detectors as $detector) {
                if (method_exists($detector, 'setFindingPolicy')) {
                    $detector->setFindingPolicy($timePolicy);
                }
            }
        }

        return $detectors;
    }

    public function run(ReplayManifest $manifest, ?FeatureCalculator $calculator = null): ReplayResult
    {
        $calculator ??= new FeatureCalculator();
        $detectors = ($this->detectorFactory)();
        $cycleModel = $this->cycleModel ? new CycleModel() : null;

        $transitions = [];
        $snapshots = [];
        $rows = 0;

        foreach ($this->readRows($manifest) as $row) {
            $vector = $this->buildVector($calculator, $manifest, $row, $cycleModel);
            $rows++;

            foreach ($detectors as $detector) {
                foreach ($detector->process($vector) as $finding) {
                    $transitions[] = $this->record($manifest, $row, $detector, $finding);
                }
            }

            if ($this->checkpointEvery !== null && $rows % $this->checkpointEvery === 0) {
                $snapshots[] = $this->snapshot($calculator, $detectors, $row, $cycleModel);
            }
        }

        return new ReplayResult(
            sensorId: $manifest->sensorId,
            rows: $rows,
            transitions: $transitions,
            stateSnapshots: $snapshots,
            finalState: $snapshots === [] ? null : $snapshots[count($snapshots) - 1],
        );
    }

    /**
     * @param array{line: int, datetime: DateTimeImmutable, value: float|int} $row
     */
    public function buildVector(
        FeatureCalculator $calculator,
        ReplayManifest $manifest,
        array $row,
        ?CycleModel $cycleModel = null,
    ): FeatureVector {
        $features = $this->timeMode
            ? $calculator->computeMeasurement(new Measurement(
                sensorId: $manifest->sensorId,
                observedAt: $row['datetime'],
                value: $row['value'],
            ))
            : $calculator->compute($row['value']);

        $features['sensor_id'] = $manifest->sensorId;
        $features['datetime'] = $row['datetime']->format('Y-m-d\TH:i:sP');

        if ($cycleModel !== null) {
            $features = self::withCycleFeatures($features, $cycleModel, $row);
        }

        return new FeatureVector($features);
    }

    /**
     * The model is fed the observation it has already seen, so the residual for
     * sample t never depends on t+1.
     *
     * @param array<string, mixed> $features
     * @param array{line: int, datetime: DateTimeImmutable, value: float|int} $row
     * @return array<string, mixed>
     */
    private static function withCycleFeatures(array $features, CycleModel $model, array $row): array
    {
        $timestamp = (float)$row['datetime']->format('U.u');
        $value = (float)$row['value'];

        $features[Feature::RESIDUAL->value] = $model->residual($timestamp, $value);
        $features[Feature::RESIDUAL_SCALE->value] = $model->residualScale($timestamp);
        $features[Feature::CYCLE_PERIOD->value] = $model->periodSeconds();
        $features[Feature::CYCLE_PHASE->value] = $model->phase($timestamp);
        $features[Feature::CYCLE_CONFIDENCE->value] = $model->confidence();

        $model->observe($timestamp, $value);

        return $features;
    }

    /**
     * @return Generator<int, array{line: int, datetime: DateTimeImmutable, value: float|int}>
     */
    public function readRows(ReplayManifest $manifest): Generator
    {
        $path = $manifest->fixturePath();
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Replay fixture not readable: {$path}");
        }

        try {
            $header = fgetcsv($handle, escape: '\\');
            if ($header === false) {
                return;
            }
            $names = array_map(static fn($cell) => (string)$cell, $header);
            $names[0] = ltrim($names[0], "\xEF\xBB\xBF");
            $timeIndex = $this->columnIndex($names, $manifest->timeColumn, ['time', 'datetime', 'timestamp']);
            $valueIndex = $this->columnIndex($names, $manifest->valueColumn ?? '', ['value', 'reading'])
                ?? (array_key_exists(1, $names) ? 1 : null);

            if ($timeIndex === null || $valueIndex === null) {
                throw new RuntimeException("Could not locate time/value columns in {$path}");
            }

            $line = 1;
            while (($cells = fgetcsv($handle, escape: '\\')) !== false) {
                $line++;
                if (count($cells) <= max($timeIndex, $valueIndex)) {
                    continue;
                }
                $time = trim((string)$cells[$timeIndex]);
                $rawValue = trim((string)$cells[$valueIndex]);
                if ($time === '' || $rawValue === '') {
                    continue;
                }

                yield [
                    'line' => $line,
                    'datetime' => ReplayManifest::parse($time, $manifest->timezoneObj()),
                    'value' => str_contains($rawValue, '.') ? (float)$rawValue : (int)$rawValue,
                ];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<int, string> $header
     * @param array<int, string> $candidates
     */
    private function columnIndex(array $header, string $exact, array $candidates): ?int
    {
        foreach ($header as $index => $name) {
            if (strcasecmp(trim($name), $exact) === 0) {
                return $index;
            }
        }
        foreach ($header as $index => $name) {
            $lower = strtolower(trim($name));
            foreach ($candidates as $candidate) {
                if (str_contains($lower, $candidate)) {
                    return $index;
                }
            }
        }
        return null;
    }

    /**
     * @param array{line: int, datetime: DateTimeImmutable, value: float|int} $row
     * @return array<string, mixed>
     */
    private function record(
        ReplayManifest $manifest,
        array $row,
        DetectorInterface $detector,
        AnalyticalFinding $finding,
    ): array {
        return [
            'sensor_id' => $manifest->sensorId,
            'detector' => $finding->getDetector(),
            'finding' => $finding->getFinding(),
            'key' => $finding->getDetector() . ':' . $finding->getFinding(),
            'state' => $finding->getState()->value,
            'datetime' => $finding->getDatetime() !== ''
                ? $finding->getDatetime()
                : $row['datetime']->format('Y-m-d\TH:i:sP'),
            'line' => $row['line'],
            'raw' => $row['value'],
            'severity' => $finding->getSeverity(),
            'strength' => $finding->getStrength(),
            'certainty' => $finding->getCertainty(),
            'conditionActive' => $finding->isConditionActive(),
            'evidence' => array_map(
                fn($e) => $e->toArray(),
                $finding->getEvidence(),
            ),
        ];
    }

    /**
     * @param array<int, DetectorInterface> $detectors
     * @param array{line: int, datetime: DateTimeImmutable, value: float|int} $row
     * @return array<string, mixed>
     */
    private function snapshot(
        FeatureCalculator $calculator,
        array $detectors,
        array $row,
        ?CycleModel $cycleModel = null,
    ): array {
        $detectorState = [];
        foreach ($detectors as $detector) {
            $detectorState[$detector::class] = $detector->getState();
        }

        return [
            'line' => $row['line'],
            'datetime' => $row['datetime']->format('Y-m-d\TH:i:sP'),
            'calculator' => $calculator->jsonSerialize(),
            'detectors' => $detectorState,
            'cycleModel' => $cycleModel?->getState(),
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<int, DetectorInterface> $detectors
     */
    public static function restoreState(
        array $snapshot,
        FeatureCalculator $calculator,
        array $detectors,
    ): void {
        $calculator->restoreState($snapshot['calculator'] ?? []);

        foreach ($detectors as $detector) {
            $state = $snapshot['detectors'][$detector::class] ?? null;
            if ($state !== null) {
                $detector->restoreState($state);
            }
        }
    }
}
