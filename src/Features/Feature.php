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
 * Enumerates all computed features that can appear in a FeatureVector.
 * Each case maps to the string key used in the Redis event payload.
 */
enum Feature: string
{
    // Current
    case RAW = 'raw';
    case SMA3 = 'sma3';
    case SMA5 = 'sma5';
    case EMA = 'ema';

    // Rolling
    case DERIVATIVE = 'derivative';
    case DIRECTION = 'direction';
    case NOISE = 'noise';
    case RANGE_5M = 'range_5m';
    case RANGE_1H = 'range_1h';
    case SAMPLE_AGE = 'sample_age';
    case SAMPLE_INTERVAL = 'sample_interval';

    // Statistical
    case MEAN = 'mean';
    case STDDEV = 'stddev';
    case MEAN_24H = 'mean24h';
    case STDDEV_24H = 'stddev24h';
    case MIN_24H = 'min24h';
    case MAX_24H = 'max24h';
    case MEDIAN = 'median';
    case MAD = 'mad';
    case IQR = 'iqr';
    case PERCENTILE_95 = 'percentile95';

    // Forecast / EWMA / CUSUM
    case FORECAST_RESIDUAL = 'forecast_residual';
    case EWMA = 'ewma';
    case CUSUM = 'cusum';

    // Cycle / phase model
    case RESIDUAL = 'residual';
    case RESIDUAL_SCALE = 'residual_scale';
    case CYCLE_PERIOD = 'cycle_period';
    case CYCLE_PHASE = 'cycle_phase';
    case CYCLE_CONFIDENCE = 'cycle_confidence';

    // Stream state
    case WARMUP = 'warmup';
    case GAP_RESET = 'gap_reset';

    // SPC control limits
    case CONTROL_LIMIT_UPPER = 'control_limit_upper';
    case CONTROL_LIMIT_LOWER = 'control_limit_lower';
    case CONTROL_LIMIT_CENTER = 'control_limit_center';

    // Process
    case REGRESSION_SLOPE = 'regression_slope';
    case REGRESSION_R2 = 'regression_r2';

    /**
     * Group features by their category prefix.
     *
     * @return array<string, self[]>
     */
    public static function byCategory(): array
    {
        $groups = [];
        foreach (self::cases() as $case) {
            $prefix = explode('_', $case->value)[0];
            $groups[$prefix][] = $case;
        }
        return $groups;
    }
}
