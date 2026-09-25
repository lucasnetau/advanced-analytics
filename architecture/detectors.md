# Industrial Analytics Pipeline Architecture

| Layer                                       | Purpose                                                                                                                                      | Input                                                                      | Output                                                   | Responsibility                                                                                                                                                 | Examples                                                                                                  |
| ------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------- | -------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- |
| **Measurement**                             | Ingest raw telemetry from sensors into the analytics pipeline.                                                                               | Sensor readings (temperature, humidity, pressure, power, door state, etc.) | `Sensor:Measurement:New` events                          | Normalise measurements, validate quality, timestamp data, persist to TimescaleDB, publish measurement events.                                                  | Temperature = -18.2°C, Door = Open, Power = 420W                                                          |
| **Feature Providers**                       | Compute reusable analytical features from raw measurements. Each provider is independent and contributes features without interpreting them. | Measurement events and historical data                                     | Partial feature updates                                  | Calculate statistical, temporal and signal-processing features that can be reused by all detectors.                                                            | Rolling averages, regression slope, Z-score, EWMA, derivative, variance, forecast, seasonality            |
| **Feature Vector**                          | Immutable snapshot containing all computed features for a measurement. This is the common input to every detector.                           | Outputs from all Feature Providers                                         | `FeatureVector`                                          | Aggregate all available features into a strongly typed object with metadata. Acts as the contract between feature engineering and detection.                   | Mean24h, StdDev24h, EMA, Direction, Forecast Residual, Noise                                              |
| **Generic Detectors**                       | Perform reusable signal analytics that apply to any analogue sensor regardless of domain.                                                    | Feature Vector                                                             | Generic analytical findings                              | Detect statistical abnormalities, trends and signal quality issues without domain knowledge.                                                                   | TrendDetector, NelsonDetector, CUSUMDetector, SpikeDetector, DriftDetector                                |
| **Behaviour Detectors**                     | Interpret how a sensor behaves over time, independent of the asset being monitored.                                                          | Feature Vector and Generic Findings                                        | Behaviour findings                                       | Detect operational behaviours such as recovery, oscillation, stability or excessive rates of change.                                                           | RecoveryDetector, OscillationDetector, TimeOutsideBandDetector                                            |
| **Process Detectors**                       | Understand the engineering process by correlating multiple sensors and behaviour findings.                                                   | Behaviour findings, Feature Vectors and multiple sensor inputs             | Process findings                                         | Model domain-specific processes such as refrigeration cycles, compressor operation and defrost behaviour.                                                      | CompressorDutyDetector, DoorRecoveryDetector, DefrostDetector, CoolingEfficiencyDetector                  |
| **Diagnosis Detectors**                     | Produce likely fault diagnoses by combining evidence from multiple process and behaviour findings.                                           | Process findings and analytical evidence                                   | Diagnostic findings                                      | Apply deterministic expert rules to infer probable root causes and equipment faults.                                                                           | DirtyCondenserDetector, RefrigerantLeakDetector, DoorSealLeakDetector, CompressorWearDetector             |
| **Analytical Findings**                     | Central repository of evidence generated by all detectors. Represents the current analytical state of a sensor or asset.                     | Detector outputs                                                           | `AnalyticalFinding` events and persisted findings        | Maintain active/resolved findings, confidence, evidence and severity. Publish state changes to the event bus.                                                  | WarmingTrend, RecoverySlow, HighDutyCycle, DirtyCondenserLikely                                           |
| **Correlation Engine / Asset Context / AI** | Combine analytical findings into higher-level asset intelligence and business outcomes.                                                      | Analytical findings from multiple sensors and assets                       | Asset insights, alerts, recommendations and AI summaries | Correlate findings across sensors, maintain asset context, trigger workflows and optionally invoke AI for explanation, hypothesis ranking and recommendations. | "Freezer 3 cooling efficiency deteriorating", maintenance recommendation, AI-generated diagnostic summary |

Measurement
│
▼
Feature Providers
│
▼
Feature Vector
│
▼
Generic Detectors
│
▼
Behaviour Detectors
│
▼
Process Detectors
│
▼
Diagnosis Detectors
│
▼
Analytical Findings
│
▼
Correlation Engine / Asset Context / AI

## Design Principles
| Principle                    | Description                                                                                                                                                      |
| ---------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Single Responsibility**    | Every layer performs one well-defined task and exposes a clean interface to the next layer.                                                                      |
| **Evidence-Based Analytics** | Detectors produce objective analytical findings rather than alarms or diagnoses.                                                                                 |
| **Composable Pipeline**      | Higher layers consume findings from lower layers, enabling increasingly sophisticated reasoning without duplicating logic.                                       |
| **Reusable Components**      | Feature Providers and Generic Detectors are asset-agnostic and can be reused across refrigeration, pools, cooling towers, HVAC and other industrial systems.     |
| **Deterministic First**      | All statistical analysis and diagnosis are deterministic and fully explainable. AI is optional and operates only after sufficient evidence has been accumulated. |
| **Event-Driven**             | Every significant state transition is published as an event, allowing independent services to consume analytics in real time.                                    |
| **Incremental Processing**   | The platform updates state using streaming algorithms rather than repeatedly scanning historical measurements.                                                   |
| **Replayable**               | Given the same measurement history, the pipeline will always produce the same analytical findings, enabling testing, auditing and historical replay.             |

This architecture deliberately separates feature engineering, signal analysis, process understanding, and fault diagnosis. By the time the pipeline reaches the AI layer, the raw telemetry has already been transformed into structured, deterministic evidence, allowing the AI to focus on explanation, hypothesis refinement and recommendations rather than statistical computation. This separation makes the platform scalable, testable and readily extensible to new industrial domains.

## Feature Providers
Feature Providers layer before the detectors. These providers are responsible for producing reusable analytical features that every detector can consume.

Currently implemented as one provider until we need to split for maintainability reasons

| Feature Provider          | Produces                                             |
| ------------------------- | ---------------------------------------------------- |
| RollingStatisticsProvider | Mean, median, min, max, variance, standard deviation |
| RegressionProvider        | Slope, intercept, R²                                 |
| ForecastProvider          | Forecast value, residual, confidence                 |
| SeasonalityProvider       | Daily/weekly expected values                         |
| SPCProvider               | Control limits, z-score, EWMA, CUSUM inputs          |
| SignalQualityProvider     | Missing samples, jitter, flatline detection          |
| TimeProvider              | Sample interval, elapsed time, duration in state     |

## Detector Design
### Layer Design
| Layer  | Purpose                                              |
| ------ |------------------------------------------------------|
| **L1** | Generic signal analytics (works on any sensor)       |
| **L2** | Behaviour analytics (understands sensor behaviour)   |
| **L3** | Process analytics (understands processes)            |
| **L4** | Asset diagnosis (combines evidence into likely faults) |

### Layer 1 - Generic Analytics Detectors
Reusable generic analytics and feature detectors for all parameters, processes, and systems.

| Detector                     | Description                                                                | Uses                                                 | Inputs                                              | Outputs                                            | Implementation                                                                                                                                   |
| ---------------------------- | -------------------------------------------------------------------------- | ---------------------------------------------------- | --------------------------------------------------- |----------------------------------------------------| ------------------------------------------------------------------------------------------------------------------------------------------------ |
| **TrendDetector**            | Detects long-term increasing, decreasing or stable trends.                 | Detect gradual warming/cooling.                      | Linear regression slope, R², direction persistence. | TrendingUp, TrendingDown, StableTrend.             | Calculate regression over configurable windows (15 min, 1 h, 24 h). Combine slope with R² and direction persistence into a trend strength score. |
| **NelsonDetector**           | Applies Nelson SPC rules to detect statistical process control violations. | Early detection of process changes before alarms.    | Current value, baseline mean, baseline σ.           | Nelson Rule 1–8 findings.                          | Maintain small ring buffers (max 15 samples). Evaluate each Nelson rule incrementally and emit AnalyticalFindings on state transitions.          |
| **EWMADetector**             | Uses exponentially weighted moving average to detect subtle shifts.        | Slow process drift hidden by noise.                  | EWMA feature.                                       | EWMAHigh, EWMALow.                                 | Maintain EWMA incrementally using configurable α. Compare against dynamic control limits.                                                        |
| **CUSUMDetector**            | Detects cumulative small deviations.                                       | Detect slow refrigeration degradation.               | Mean, baseline, current value.                      | PositiveCUSUM, NegativeCUSUM.                      | Maintain positive and negative cumulative sums. Reset when crossing zero.                                                                        |
| **DriftDetector**            | Detects long-term baseline movement.                                       | Sensor calibration drift or gradual efficiency loss. | Daily mean, weekly mean.                            | BaselineDrifting.                                  | Compares short-term mean (20 samples) vs long-term baseline (1000 samples). Fractional deviation >2% triggers.                                                       |
| **SpikeDetector**            | Detects isolated abnormal samples.                                         | Electrical interference or sensor glitches.          | Current sample, neighbours.                         | PositiveSpike, NegativeSpike.                      | Compare current value to rolling median/MAD or short SMA. Ignore persistent changes.                                                             |
| **StepDetector**             | Detects sudden permanent value changes.                                    | Calibration changes, process changes.                | Previous baseline, new baseline.                    | StepIncrease, StepDecrease.                        | Compares first-half vs second-half of 20-sample buffer. Uses local stddev for threshold (not inflated by the step itself).                                                                     |
| **NoiseDetector**            | Measures signal stability.                                                 | Detect failing probes or electrical noise.           | Rolling stddev, MAD.                                | NoiseIncreasing, NoiseHigh.                        | Compares short-term noise (rolling stddev) vs long-term baseline stddev. Ratios ≥2.0 = high, ≥1.5 = increasing.                                                                                            |
| **ForecastResidualDetector** | Compares actual values against forecast.                                   | Detect unexpected process behaviour.                 | Forecast, residual.                                 | ForecastDeviation.                                 | Uses regression slope+mean to forecast next value. Residual >2σ triggers.                                                                 |
| **SensorHealthDetector**     | Monitors measurement quality.                                              | Detect sensor failures.                              | Sample age, variance, missing data.                 | SensorStuck, MissingSamples, Flatline, BadQuality, SignalSaturated, ResolutionLoss. | Tracks timestamps for gaps >5min. Counts consecutive identical values (≥10 = flatline). Near-zero range over 20 samples = stuck. ≥12 of last 20 samples pinned at a configured measurement limit = saturated. Sudden jump in repeated consecutive values vs the baseline zero-delta fraction = resolution loss (baseline frozen while active).                                 |

### Layer 2 - Behaviour Analytics
These understand how a parameter behaves but not why.

| Detector                    | Description                                                                                                                                                                                        | Uses                                                                                                                             | Inputs                                                                                     | Outputs                                                                                                                                                      | Implementation                                                                                                                                                                                                          |
| --------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **CycleDetector**           | Detects complete operating cycles by identifying transitions between stable, increasing and decreasing process states. Measures cycle characteristics without interpreting the underlying process. | Repeating behaviours such as fill/drain, rise/fall, pressure cycles, dosing cycles, thermal cycles and other periodic processes. | Trend findings, CUSUM findings, Stability findings, Direction persistence (optional), Time | `CycleStarted`, `CyclePhaseChanged`, `CyclePeak`, `CycleTrough`, `CycleCompleted`, `CycleAborted`, cycle duration, phase durations, amplitude, rate metrics. | Event-driven state machine that tracks transitions between rising, falling and stable phases. Records extrema, measures phase durations and rates, and emits a completed cycle object for downstream process detectors. |
| **RecoveryDetector**        | Measures the time and characteristics required for a parameter to return to its expected operating region following an excursion.                                                                  | Measuring process recovery after disturbances, control actions or external events.                                               | Cycle events, Trend findings, Stability findings, Configured operating band.               | `RecoveryStarted`, `RecoveryCompleted`, `RecoverySlow`, `RecoveryFailed`, recovery duration, recovery rate.                                                  | State machine that detects the start of a recovery phase, tracks progress towards the normal operating band, and records duration, rate and completion status.                                                          |
| **RateOfChangeDetector**    | Measures the rate at which a parameter changes over time and identifies unusually fast or slow transitions.                                                                                        | Detect process acceleration, slowing responses, rapid changes or sluggish behaviour.                                             | Derivative, Regression slope, Time.                                                        | `IncreasingRate`, `DecreasingRate`, `RapidChange`, `SlowChange`.                                                                                             | Calculate average and instantaneous rates over configurable windows using derivatives and regression. Compare against historical or configured expectations.                                                            |
| **OscillationDetector**     | Detects repeated alternating behaviour around an operating point. Measures oscillation frequency, amplitude and persistence.                                                                       | Identify unstable control loops, cyclic behaviour, resonance or repeated process fluctuations.                                   | Direction changes, Trend findings, Variance, Cycle events (optional).                      | `OscillationStarted`, `OscillationDetected`, `OscillationEnded`, oscillation period, amplitude, persistence.                                                 | Detect repeated reversals in direction with consistent amplitude and period. Optionally use autocorrelation or spectral analysis for longer windows.                                                                    |
| **StabilityDetector**       | Determines whether a parameter has reached and maintained a stable operating state.                                                                                                                | Identify steady-state operation before higher-level analysis.                                                                    | Variance, Derivative, Trend findings.                                                      | `Stable`, `Unstable`, `StabilityAchieved`, `StabilityLost`.                                                                                                  | Combine rolling variance, derivative magnitude and trend confidence to determine whether the process is operating within a stable region.                                                                               |
| **TimeOutsideBandDetector** | Measures the duration that a parameter remains outside a configured operating band or expected range.                                                                                              | Monitor process compliance, excursion duration and operational limits.                                                           | Current value, Configured operating band, Time.                                            | `BandExceeded`, `BandRecovered`, `TimeOutsideBand`, excursion duration.                                                                                      | Maintain timers while the parameter remains outside configurable limits and emit events when thresholds or recovery conditions are reached.                                                                             |
| **StateTimingDetector**     | Measures time-in-state and state transition rates for binary, enumerated and categorical parameters.                                                                                                | Generic duty cycle and short-cycling primitives for state sensors (doors, switches, compressor states).                          | Current state value, Time.                                                                 | `StateTimeout`, `RapidTransitions`, time in state, transitions per hour.                                                                                     | Track current state and entry time; emit when a state outlives the configured max duration or transitions per rolling hour exceed the configured max. Only detector supporting Binary/Enumerated/Categorical parameters. |
| **SeasonalDeviationDetector** | Compares current values against the hour-of-day baseline the parameter has historically shown.                                                                                                    | Detect broken daily patterns: behaviour at the wrong time of day that stationarity-based detectors cannot see.                   | Current value, Historical hour-of-day mean and stddev.                                     | `SeasonalDeviationHigh`, `SeasonalDeviationLow`, z-score.                                                                                                    | Maintain incremental per-hour buckets (mean, stddev, count) over the streaming history; judge against history before learning from the current sample; z-score beyond threshold triggers. Hour-of-day only; weekly buckets are the upgrade path. |                                                                             |

`RecoveryDetector` would see

```
Trend Up

↓

Trend Down

↓

Stable
```

and say

```
Recovery Cycle

Duration

6m 18s
```
instead of exposing all four lower-level findings.

### Layer 3 - Process Detectors
These understand a Process domain

#### Refrigeration
These understand refrigeration systems.

| Detector                        | Description                                     | Uses                                       | Inputs                                                   | Outputs                                          | Implementation                                                                                     |
| ------------------------------- | ----------------------------------------------- | ------------------------------------------ | -------------------------------------------------------- | ------------------------------------------------ | -------------------------------------------------------------------------------------------------- |
| **CompressorDutyDetector**      | Measures compressor runtime and cycling.        | Detect excessive runtime or short cycling. | Compressor status or power sensor.                       | HighDutyCycle, ShortCycling.                     | Maintain ON/OFF state machine and calculate runtime %, starts/hour and average cycle lengths.      |
| **DoorRecoveryDetector**        | Correlates door events with recovery.           | Assess door-related temperature recovery.  | Door sensor, RecoveryDetector.                           | RecoveryNormal, RecoverySlow.                    | Start recovery timer on door close and compare against historical recovery baseline.               |
| **DefrostDetector**             | Identifies automatic defrost cycles.            | Verify successful defrost operation.       | Temperature, compressor state.                           | DefrostStarted, DefrostCompleted, DefrostFailed. | Detect characteristic warming followed by rapid cooling. Validate duration and recovery.           |
| **CoolingEfficiencyDetector**   | Measures refrigeration efficiency.              | Detect deteriorating performance.          | Recovery findings, compressor duty, ambient temperature. | CoolingEfficiencyReduced.                        | Calculate cooling achieved per unit compressor runtime and compare against historical performance. |
| **SetpointAchievementDetector** | Determines ability to reach target temperature. | Detect underperforming systems.            | Temperature, configured setpoint.                        | UnableToReachSetpoint.                           | Monitor duration outside target despite compressor operation.                                      |

CoolingEfficiencyDetector would compare

```
Recovery #1

5m

Recovery #2

6m

Recovery #3

8m

Recovery #4

10m
```
and emit

`Recovery Time Increasing`

Long before food temperature becomes unsafe.

#### Layer 4 - Asset Diagnosis Detectors
These consume findings from previous layers rather than raw measurements.

#### Refrigeration

| Detector                    | Description                               | Uses                                     | Inputs                                                                       | Outputs                | Implementation                                                                         |
| --------------------------- | ----------------------------------------- | ---------------------------------------- | ---------------------------------------------------------------------------- | ---------------------- | -------------------------------------------------------------------------------------- |
| **DirtyCondenserDetector**  | Diagnoses reduced heat rejection.         | Predict condenser cleaning.              | High duty cycle, slow recovery, increasing power.                            | DirtyCondenserLikely.  | Rule-based evidence weighting combining multiple findings.                             |
| **RefrigerantLeakDetector** | Detects probable refrigerant loss.        | Maintenance planning.                    | Long runtime, poor cooling, inability to reach setpoint.                     | RefrigerantLeakLikely. | Correlate persistent cooling degradation with reduced cooling capacity over time.      |
| **DoorSealLeakDetector**    | Detects poor door sealing.                | Detect energy loss.                      | Frequent warming, overnight recovery failures, excessive compressor runtime. | DoorSealLeakLikely.    | Compare overnight behaviour with historical baseline and ambient conditions.           |
| **EvaporatorIceDetector**   | Detects evaporator icing.                 | Predict defrost or service requirements. | Increasing recovery times, abnormal defrost behaviour, high duty cycle.      | EvaporatorIceLikely.   | Correlate gradual recovery degradation with defrost effectiveness.                     |
| **CompressorWearDetector**  | Detects declining compressor performance. | Predict compressor replacement.          | Runtime trends, cooling efficiency, cycling behaviour.                       | CompressorWearLikely.  | Long-term trend analysis of compressor performance metrics with evidence accumulation. |

