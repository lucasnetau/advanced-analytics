<?php declare(strict_types=1);

namespace EdgeTelemetrics\AdvancedAnalytics\Parameter;

enum SamplingType: string
{
    case Periodic = 'periodic';
    case Streaming = 'streaming';
    case EventDriven = 'event_driven';
    case OnDemand = 'on_demand';
}
