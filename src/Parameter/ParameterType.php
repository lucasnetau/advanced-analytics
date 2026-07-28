<?php declare(strict_types=1);

namespace EdgeTelemetrics\AdvancedAnalytics\Parameter;

enum ParameterType: string
{
    case Continuous = 'continuous';
    case Discrete = 'discrete';
    case Binary = 'binary';
    case Enumerated = 'enumerated';
    case Categorical = 'categorical';
}
