<?php declare(strict_types=1);

namespace EdgeTelemetrics\AdvancedAnalytics\Parameter;

enum DataSource: string
{
    case Online = 'online';
    case Manual = 'manual';
    case Laboratory = 'laboratory';
    case Calculated = 'calculated';
}
