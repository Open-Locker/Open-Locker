#pragma once

#include <stdbool.h>
#include <stdint.h>

#include "lc_domain/command.h"
#include "lc_domain/identity.h"
#include "lc_ports/command_journal_port.h"
#include "lc_ports/locker_bus_port.h"
#include "lc_ports/outbound_port.h"
#include "lc_trace/tracer.h"

/*
 * Tracing around the application (ADR-0092). Each function takes a port and
 * returns one that calls it once, with the same arguments and the same result,
 * and records a span. The application does not know that it is traced.
 *
 * Doors are polled twice a second; polls, heartbeats and snapshots get no span.
 */

#define LC_TRACED_TOPIC_MAX 80

/* Attribute keys, the same as in the backend and in the Pi client. */
#define LC_ATTR_MESSAGING_SYSTEM "messaging.system"
#define LC_ATTR_DESTINATION "messaging.destination.name"
#define LC_ATTR_MESSAGE_ID "messaging.message.id"
#define LC_ATTR_TRANSACTION_ID "open_locker.transaction_id"
#define LC_ATTR_LOCKER_UUID "open_locker.locker_uuid"
#define LC_ATTR_COMPARTMENT_NUMBER "open_locker.compartment_number"
#define LC_ATTR_ACTION "open_locker.action"
#define LC_ATTR_EVENT "open_locker.event"
#define LC_ATTR_BOARD_ADDRESS "open_locker.hardware.board_address"
#define LC_ATTR_COMPARTMENT_ADDRESS "open_locker.hardware.compartment_address"
/* Known to this firmware only. */
#define LC_ATTR_ERROR_CODE "open_locker.error_code"
#define LC_ATTR_UNLOCK_RESULT "open_locker.hardware.unlock_result"
#define LC_ATTR_BUS_WAIT_US "open_locker.hardware.bus_wait_us"

/* Caller-allocated. Fields are private, except that the caller sets the first five. */
typedef struct {
    lc_tracer_t tracer;
    /* Empty on a device that is not enrolled. */
    char locker_uuid[LC_UUID_SIZE];
    char command_topic[LC_TRACED_TOPIC_MAX + 1];
    char response_topic[LC_TRACED_TOPIC_MAX + 1];
    char event_topic[LC_TRACED_TOPIC_MAX + 1];
    /* The wire string of an error. */
    const char *(*error_code)(lc_error_t error);
    lc_command_journal_port_t journal;
    lc_locker_bus_port_t bus;
    lc_outbound_port_t outbound;
} lc_traced_t;

lc_command_journal_port_t lc_traced_journal(lc_traced_t *traced,
                                            const lc_command_journal_port_t *journal);
lc_locker_bus_port_t lc_traced_bus(lc_traced_t *traced, const lc_locker_bus_port_t *bus);
lc_outbound_port_t lc_traced_outbound(lc_traced_t *traced, const lc_outbound_port_t *outbound);

/* Around the handling of one command: the span every other one of it hangs below. */
void lc_traced_command_begin(lc_traced_t *traced, const lc_command_t *command);
void lc_traced_command_end(lc_traced_t *traced);
