<?php declare(strict_types=1);

namespace EdgeTelemetrics\AdvancedAnalytics\Parameter;

enum ValueDomain: string
{
    case Numeric = 'numeric';
    case Percentage = 'percentage';
    case Boolean = 'boolean';
    case Category = 'category';
    case Timestamp = 'timestamp';
}
