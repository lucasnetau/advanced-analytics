<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Detector;

use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;

/**
 * Contract for all analytical detectors.
 *
 * Static requires() declares which FeatureVector keys the detector reads.
 * process() accepts a new measurement, updates internal state, and returns findings.
 * evaluate() performs detection logic without mutating state.
 */
interface DetectorInterface
{
    /**
     * Features required by this detector.
     * @return array<int, \EdgeTelemetrics\AdvancedAnalytics\Features\Feature>
     */
    public static function requires(): array;

    /**
     * Whether this detector supports the given sensor configuration.
     * Return true to analyse, false to skip.
     */
    public static function supports(ParameterDefinition $parameter): bool;

    /**
     * Accept a new measurement, update internal state, and return any findings.
     * @return array<int, \EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding>
     */
    public function process(FeatureVector $features): array;

    /**
     * Run detection logic against current state. Does not mutate state.
     * @return array<int, \EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding>
     */
    public function evaluate(FeatureVector $features): array;

    /**
     * Export detector state for persistence.
     * @return array<string, mixed>
     */
    public function getState(): array;

    /**
     * Restore detector state from persistence.
     * @param array<string, mixed> $state
     */
    public function restoreState(array $state): void;
}
