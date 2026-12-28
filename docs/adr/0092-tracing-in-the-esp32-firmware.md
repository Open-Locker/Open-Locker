# ADR-0092: Traces and logs from the ESP32 firmware

## Status

Proposed

## Date

2026-12-22

## Context

A trace of an open ends at the broker when the locker bank runs the ESP32
firmware. The backend and the Pi client send traces and logs to an OpenTelemetry
collector ([ADR-0042](0042-opentelemetry-tracing-strategy.md)). The firmware
ignores `traceparent` and keeps its log on the USB console.

- The firmware protects real doors. Telemetry must not delay, repeat or refuse
  an unlock.
- One owner task runs every use case, and its input queues have a budget of
  24 KiB ([ADR-0080](0080-esp32-owner-task.md)).
- The ESP32-S3 has PSRAM ([ADR-0091](0091-esp32-s3-as-the-only-firmware-target.md)).
- A changed NVS record is not readable any more: the firmware checks its size.

## Decision

1. The firmware follows ADR-0042: the same span names, attribute keys and
   exclusions, `traceparent` in the MQTT payload, and OTLP over HTTP. Responses
   and events carry a `traceparent`. State messages carry none.
2. A command gives one consumer span with these children: owner queue wait,
   journal claim, RS485 unlock, journal complete, and the publish of the
   response up to the acknowledgement of the broker. A later door event joins
   the trace of its command.
3. The spans come from wrappers around the ports of the application
   (`lc_trace`). A wrapper calls the port once and returns its result. The
   application does not know that it is traced.
4. Finished spans and log lines go into two rings in PSRAM. A task with a low
   priority sends them. When a ring is full, the oldest entry is lost and
   counted. No task waits for the collector. The ports and counters of the
   tracer stay in internal RAM, so an unlock follows no pointer in PSRAM.
5. Tracing is off on a unit without a working PSRAM. A unit in service also
   needs a collector: without one it records nothing. A unit in bench mode needs
   no collector: it records and never sends. The console command `trace`
   shows the newest spans.
6. The installer enters the collector URL and one optional header at
   commissioning. The setup network carries them as two new optional items of
   `ol-config` v1. NVS holds them in a record of their own. A reset removes
   them.
7. The URL must start with `https://`, and the certificate is checked. Only a
   development build accepts `http://`. The firmware does not follow a redirect,
   because the redirect would take the header to another server.
8. The firmware sends a batch again only after a network error or an HTTP
   status that OTLP names as retryable. It drops and counts a batch that the
   collector refuses.
9. `service.name` is `open-locker-firmware`, and `service.instance.id` is the
   locker UUID.

## Rationale

Wrappers keep the safety property easy to check: test S9-H05 compares each
unlock with and without tracing. The rings in PSRAM keep 4096 spans and 4096
log lines. That is the data of about 580 opens.

A service name of its own shows which controller a locker bank uses. The
queries on attributes stay the same for both.

The firmware writes OTLP as JSON, because the MQTT codec already has a JSON
writer.

## Alternatives Considered

### Alternative A: Send the spans over MQTT, and let the backend forward them

- Pros: no second TLS connection, no collector address in the unit.
- Cons: the backend becomes a telemetry relay, and a broker failure hides its
  own traces.
- Why not chosen: ADR-0042 sends telemetry straight to the collector.

### Alternative B: Use the OpenTelemetry C++ SDK

- Pros: a complete implementation.
- Cons: C++, heap use on each span, and no ESP-IDF port from the project.
- Why not chosen: the firmware needs only a small part of it.

### Alternative C: Add the collector to the network settings record

- Pros: one record.
- Cons: the record changes its size, so each unit loses its settings after an
  upgrade.
- Why not chosen: an upgrade would take units off the network.

## Consequences

### Positive

- One trace shows the request, the backend, the wait for the bus and the lock.
- The log of a unit is readable without a USB cable.

### Negative

- A second TLS connection while data is sent.
- About 4.2 MiB of PSRAM. The queued commands take 1 KiB more internal RAM.
- An older firmware refuses an `ol-config` with a collector.
- The collector overlay of this repository serves plain HTTP. A release build
  needs HTTPS in front of it.

### Risks

- The header is a secret in NVS. NVS is not encrypted before #387.
- With an `http://` collector, a development build sends the header without
  encryption. Use only a test key there.
- A wrong collector URL or header loses data. `trace` shows the count.
- Log lines can hold the name of the Wi-Fi network.

## Rollout / Migration

Nothing changes for a unit without a collector. How to add one to an enrolled
unit depends on the build:

- Development build: run `commission.py --usb --traces`. The enrollment stays.
- Release build: reset the unit, then run `commission.py --softap --traces` with a
  new token. The setup network opens only after a reset
  ([ADR-0074](0074-esp32-softap-provisioning.md)).

## Confirmation

- S9-H01 to S9-H21, and the tests of the HTTP adapter on the ESP-IDF host
  target.
- On the bench: `trace` shows the seven spans of an open.
- With a collector: one trace holds the spans of the backend and the unit, and
  HW-C9 shows enough free internal RAM while the unit sends.

## Supersedes / Superseded By

- Supersedes: none (extends ADR-0042 to the firmware, and ADR-0083 with two
  optional items)
- Superseded by: none

## References

- Related issues: #455, #65, #387
- [W3C Trace Context](https://www.w3.org/TR/trace-context/#traceparent-header),
  section 3.2: "The traceparent HTTP header field identifies the incoming
  request in a tracing system"
- [OTLP specification](https://opentelemetry.io/docs/specs/otlp/#otlphttp), JSON
  Protobuf encoding: trace and span IDs are "case-insensitive hex-encoded
  strings"
- OTLP specification, section "Retryable Response Codes": "All other 4xx or 5xx
  response status codes MUST NOT be retried."
