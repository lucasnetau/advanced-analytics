<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace EdgeTelemetrics\AdvancedAnalytics\Features;

/**
 * Chooses what a level-sensitive detector should score.
 *
 * With a phase model attached to the stream, the residual is the honest signal:
 * it is centred on the level expected at this point in the cycle, so a normal
 * compressor cycle no longer reads as a level shift. Without one — or before the
 * model has seen enough cycles — it falls back to raw value against the
 * long-term baseline, which is the historical behaviour.
 */
final class LevelSignal
{
    private function __construct(
        public readonly float $value,
        public readonly float $mean,
        public readonly float $stdDev,
        public readonly Feature $feature,
        public readonly bool $residualMode,
    ) {}

    public static function fromVector(FeatureVector $features): ?self
    {
        $residual = $features->getValue(Feature::RESIDUAL);
        $scale = $features->getValue(Feature::RESIDUAL_SCALE);

        if ($residual !== null && $scale !== null && (float)$scale > 0.0) {
            return new self(
                value: (float)$residual,
                mean: 0.0,
                stdDev: (float)$scale,
                feature: Feature::RESIDUAL,
                residualMode: true,
            );
        }

        $raw = $features->getValue(Feature::RAW);
        $mean = $features->getValue(Feature::MEAN_24H);
        $stdDev = $features->getValue(Feature::STDDEV_24H);
        if ($raw === null || $mean === null || $stdDev === null) {
            return null;
        }

        return new self(
            value: (float)$raw,
            mean: (float)$mean,
            stdDev: (float)$stdDev,
            feature: Feature::RAW,
            residualMode: false,
        );
    }
}
