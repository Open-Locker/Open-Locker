#pragma once

#include <stdbool.h>
#include <stdint.h>

#include "lc_domain/command.h"
#include "lc_domain/identity.h"
#include "lc_mqtt_codec/codec.h"
#include "lc_ports/command_journal_port.h"
#include "lc_ports/locker_bus_port.h"
#include "lc_ports/outbound_port.h"

/*
 * Traces and logs of this device (ADR-0092). Everything here is a no-op, and
 * the port functions return the port they were given, while tracing is off: on
 * a board without a working PSRAM, and on a configured unit without a trace endpoint. On
 * the bench it records, so `trace` can show the spans, and sends nothing.
 */

typedef struct {
    /* Zeroed when no trace settings are stored. */
    lc_trace_settings_t settings;
    /* The device has network settings. */
    bool configured;
    /* Empty until the device is enrolled. */
    const char *locker_uuid;
} tracing_config_t;

void tracing_start(const tracing_config_t *config);

lc_command_journal_port_t tracing_journal(const lc_command_journal_port_t *journal);
/* For the owner task only; other tasks use the port that was passed in. */
lc_locker_bus_port_t tracing_bus(const lc_locker_bus_port_t *bus);
lc_outbound_port_t tracing_outbound(const lc_outbound_port_t *outbound);

/* ---- Owner task only ---- */

/* Names the calling task as the one that records spans. */
void tracing_set_owner(void);
void tracing_command_begin(const lc_command_t *command);
void tracing_command_end(void);
void tracing_publish_result(uint32_t publish_id, bool acknowledged);
/* Puts the current span into the envelope, and the message id onto the span. */
void tracing_stamp(lc_mqtt_envelope_t *envelope);

/* ---- Any task ---- */

/* How long the caller waited for the bus. Counts only on the owner task. */
void tracing_bus_waited(int64_t wait_us);
/* The `trace` console command. */
void tracing_show(void (*write)(void *ctx, const char *text), void *ctx);
