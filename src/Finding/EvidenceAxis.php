<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace EdgeTelemetrics\AdvancedAnalytics\Finding;

/**
 * Groups findings by the kind of evidence they rest on.
 *
 * One rising temperature makes TrendDetector, ForecastResidualDetector,
 * EWMADetector, CUSUMDetector, NelsonRulesDetector and StepDetector all fire.
 * They are useful corroboration, but they are not six independent
 * confirmations — they read the same signal through the same maths. The axis
 * is what a quorum may count; the cluster says which findings are related.
 */
enum EvidenceAxis: string
{
    /** Value differs from what the baseline/phase expects. */
    case LEVEL = 'level';
    /** Rate of change differs from normal. */
    case RATE = 'rate';
    /** The instrument or stream itself is suspect. */
    case HEALTH = 'health';
    /** Dispersion/regularity of the signal. */
    case STABILITY = 'stability';
    /** Repeating operating cycle. */
    case CYCLE = 'cycle';
    /** Deviation from a time-of-day expectation. */
    case SEASONAL = 'seasonal';
    /** Discrete state machine behaviour. */
    case STATE = 'state';

    /** @var array<string, self> */
    private const MAP = [
        'trending_up' => self::LEVEL,
        'trending_down' => self::LEVEL,
        'stable_trend' => self::STABILITY,
        'forecast_deviation_high' => self::LEVEL,
        'forecast_deviation_low' => self::LEVEL,
        'ewma_high' => self::LEVEL,
        'ewma_low' => self::LEVEL,
        'positive_cusum' => self::LEVEL,
        'negative_cusum' => self::LEVEL,
        'baseline_drifting' => self::LEVEL,
        'step_increase' => self::LEVEL,
        'step_decrease' => self::LEVEL,
        'band_exceeded' => self::LEVEL,
        'noise_high' => self::STABILITY,
        'noise_increasing' => self::STABILITY,
        'stable' => self::STABILITY,
        'unstable' => self::STABILITY,
        'positive_spike' => self::RATE,
        'negative_spike' => self::RATE,
        'rapid_change' => self::RATE,
        'slow_change' => self::RATE,
        'increasing_rate' => self::RATE,
        'decreasing_rate' => self::RATE,
        'sample_gap' => self::HEALTH,
        'flatline' => self::HEALTH,
        'sensor_stuck' => self::HEALTH,
        'signal_saturated' => self::HEALTH,
        'resolution_loss' => self::HEALTH,
        'oscillation_active' => self::CYCLE,
        'cycle_started' => self::CYCLE,
        'cycle_completed' => self::CYCLE,
        'cycle_aborted' => self::CYCLE,
        'recovery_active' => self::STATE,
        'recovery_slow' => self::STATE,
        'recovery_failed' => self::STATE,
        'recovery_completed' => self::STATE,
        'seasonal_deviation_high' => self::SEASONAL,
        'seasonal_deviation_low' => self::SEASONAL,
        'state_timeout' => self::STATE,
        'rapid_transitions' => self::STATE,
    ];

    /**
     * Nelson rules all read the same level series.
     *
     * @var array<string, self>
     */
    private const NELSON_RULES = [
        'rule1' => self::LEVEL,
        'rule2' => self::LEVEL,
        'rule3' => self::LEVEL,
        'rule4' => self::LEVEL,
        'rule5' => self::LEVEL,
        'rule6' => self::LEVEL,
        'rule7' => self::LEVEL,
        'rule8' => self::LEVEL,
    ];

    public static function forFinding(string $finding): ?self
    {
        if (isset(self::NELSON_RULES[$finding])) {
            return self::NELSON_RULES[$finding];
        }
        return self::MAP[$finding] ?? null;
    }

    /**
     * Human-facing cluster label for a finding, e.g. temperature_level_shift.
     */
    public static function clusterFor(string $finding): ?string
    {
        $axis = self::forFinding($finding);
        if ($axis === null) {
            return null;
        }

        $direction = match (true) {
            str_ends_with($finding, '_low'),
            str_ends_with($finding, '_down'),
            str_ends_with($finding, 'negative_cusum'),
            str_ends_with($finding, 'negative_spike') => 'falling',
            str_ends_with($finding, '_high'),
            str_ends_with($finding, '_up'),
            str_ends_with($finding, 'positive_cusum'),
            str_ends_with($finding, 'positive_spike') => 'rising',
            default => null,
        };

        $subject = match ($axis) {
            self::LEVEL => 'temperature_level_shift',
            self::RATE => 'rate_of_change',
            self::HEALTH => 'sensor_health',
            self::STABILITY => 'signal_stability',
            self::CYCLE => 'operating_cycle',
            self::SEASONAL => 'time_of_day',
            self::STATE => 'state_behaviour',
        };

        return $direction === null ? $subject : "{$subject}_{$direction}";
    }
}
