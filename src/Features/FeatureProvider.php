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
 * Interface for classes that produce feature vectors from raw measurements.
 * Allows startup validation that all features required by detectors are produced.
 *
 * TODO: This is an external contract consumed by downstream consumers outside this
 * repository. The startup-validation wiring (checking detector requires() against
 * provider produces()) is NOT yet implemented inside this library. Do not implement
 * this interface or wire validation here without coordinating with external consumers —
 * the contract surface is owned by them.
 */
interface FeatureProvider
{
    /**
     * The features this provider computes and emits.
     *
     * @return Feature[]
     */
    public static function produces(): array;
}
