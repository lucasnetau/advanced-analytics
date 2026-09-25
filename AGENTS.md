# AGENTS.md

## Project

PHP library for real-time feature detection on sensor data streams. Computes statistical features from raw measurements and applies a suite of deterministic detectors to identify trends, anomalies, process shifts, and sensor health issues.

## Requirements

- PHP 8.3+
- Composer

## Commands

```bash
composer install          # install dependencies
composer test             # run PHPUnit test suite (alias for: vendor/bin/phpunit)
```

No lint or static analysis tooling is configured. Tests are the verification gate.

## Structure

```
src/
  FeatureCalculator.php    Stateful streaming feature engineering (16 features from raw values)
  Stats.php                Stateless statistical helpers (Nelson rules, sequence helpers)
  Features/
    Feature.php            Enum of all 29 feature keys (wire format)
    FeatureVector.php      Immutable feature snapshot passed to detectors
    FeatureValue.php       Single feature value with quality provenance
    FeatureProvider.php    Interface for feature producers (external contract — see TODO in file)
  Finding/
    AnalyticalFinding.php  Immutable detector output (detector, finding, state, evidence, severity)
    Evidence.php           Typed evidence record
    FindingState.php       FSM enum: unknown→pending→active→confirmed→recovering→cleared→archived
  Detector/
    DetectorInterface.php  Contract: requires(), supports(), process(), evaluate(), getState(), restoreState()
    FindingStateMachine.php Tracks finding lifecycle (pending→active→confirmed→recovering→cleared)
    TracksFindings.php     Trait: replaces hand-rolled seenFindings with FindingStateMachine
    TrendDetector.php      L1: sustained trends (up/down/stable)
    NelsonRulesDetector.php L1: 8 Nelson SPC rules
    EWMADetector.php       L1: subtle process shifts via EWMA
    CUSUMDetector.php      L1: small persistent shifts via cumulative sums
    DriftDetector.php      L1: long-term baseline movement
    SpikeDetector.php      L1: isolated abnormal samples
    StepDetector.php       L1: sudden permanent level changes
    NoiseDetector.php      L1: signal instability / failing probes
    ForecastResidualDetector.php L1: deviations from linear forecast
    SensorHealthDetector.php L1: sample gaps, flatlines, stuck/saturated sensors, resolution loss
    StabilityDetector.php  L2: steady-state detection (coefficient of variation + trend + derivative)
    OscillationDetector.php L2: repeated alternating behaviour around an operating point
    RateOfChangeDetector.php L2: rapid/slow/accelerating/decelerating transitions
    RecoveryDetector.php   L2: time-to-return to operating band after an excursion (state machine)
    TimeOutsideBandDetector.php L2: duration outside configured operating band
    CycleDetector.php      L2: operating cycles from rising/falling/stable phase transitions (one-shot events)
    StateTimingDetector.php L2: time-in-state and transition rates for binary/enumerated/categorical parameters
    SeasonalDeviationDetector.php L2: deviations from hour-of-day baseline
  Parameter/
    ParameterDefinition.php  Sensor data descriptor (type, source, sampling, domain)
    ParameterType.php        Enum: Continuous, Discrete, Binary, Enumerated, Categorical
    DataSource.php           Enum: Online, Manual, Laboratory, Calculated
    SamplingType.php         Enum: Periodic, Streaming, EventDriven, OnDemand
    ValueDomain.php          Enum: Numeric, Percentage, Boolean, Category, Timestamp

architecture/
  detectors.md            Full pipeline design (L1-L4 layers, feature providers, design principles)

tests/
  *DetectorTest.php       One test file per detector
  L2DetectorTest.php      Shared tests for L2 behaviour detectors
  FindingStateMachineTest.php Tests for the finding lifecycle state machine
  SupportsTest.php        Tests for detector supports() gating by ParameterDefinition
  StatsTest.php           Unit tests for Stats helpers
  DetectorTestHelper.php  Shared trait: feedMeasurements(), assertFinding(), assertNoFinding()
  test_examples/          CSV fixture data for Nelson rules
```

## Architecture Layers

- **L1 Generic** — signal analytics, any sensor (DONE: 10 detectors)
- **L2 Behaviour** — sensor behaviour patterns (DONE: 8 detectors — Stability, Oscillation, RateOfChange, Recovery, TimeOutsideBand, Cycle, StateTiming, SeasonalDeviation)
- **L3 Process** — domain-specific processes e.g. refrigeration (NOT STARTED)
- **L4 Diagnosis** — fault diagnosis from evidence (NOT STARTED)

See `architecture/detectors.md` for the full design.

## Conventions

- `declare(strict_types=1)` in every file
- Detectors implement `DetectorInterface`, use `TracksFindings` trait for finding lifecycle
- Detectors emit `AnalyticalFinding` with `FindingState::PENDING` (active) — the `TracksFindings` trait + `FindingStateMachine` handles promotion to ACTIVE/CONFIRMED and RECOVERING/CLEARED
- Features keyed by `Feature` enum string values throughout
- All value objects are immutable (`readonly`)
- Zero runtime dependencies (pure PHP stdlib)
