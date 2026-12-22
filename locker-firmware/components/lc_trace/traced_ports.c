#include "lc_trace/traced_ports.h"

#include <stdio.h>
#include <string.h>

/* ---- The command journal ---- */

static bool journal_healthy(void *ctx)
{
    const lc_traced_t *traced = ctx;
    return traced->journal.healthy(traced->journal.ctx);
}

static bool journal_seen_message(void *ctx, const char *message_id)
{
    const lc_traced_t *traced = ctx;
    return traced->journal.seen_message(traced->journal.ctx, message_id);
}

static bool journal_find(void *ctx, const char *transaction_id, lc_journal_entry_t *out)
{
    const lc_traced_t *traced = ctx;
    return traced->journal.find(traced->journal.ctx, transaction_id, out);
}

static bool finish_write(lc_traced_t *traced, lc_span_t *span, bool stored)
{
    if (!stored) {
        lc_span_fail(span);
    }
    lc_tracer_end(&traced->tracer);
    return stored;
}

static bool journal_claim(void *ctx, const char *transaction_id, const char *message_id,
                          const char *action_name)
{
    lc_traced_t *traced = ctx;
    lc_span_t *span = lc_tracer_begin(&traced->tracer, "journal claim", LC_SPAN_INTERNAL, NULL, 0);
    return finish_write(traced, span,
                        traced->journal.claim(traced->journal.ctx, transaction_id, message_id,
                                              action_name));
}

static bool journal_remember_message(void *ctx, const char *transaction_id, const char *message_id)
{
    const lc_traced_t *traced = ctx;
    return traced->journal.remember_message(traced->journal.ctx, transaction_id, message_id);
}

static bool journal_complete(void *ctx, const lc_command_result_t *result)
{
    lc_traced_t *traced = ctx;
    lc_span_t *span =
        lc_tracer_begin(&traced->tracer, "journal complete", LC_SPAN_INTERNAL, NULL, 0);
    return finish_write(traced, span, traced->journal.complete(traced->journal.ctx, result));
}

static bool journal_mark_delivered(void *ctx, const char *transaction_id)
{
    const lc_traced_t *traced = ctx;
    return traced->journal.mark_delivered(traced->journal.ctx, transaction_id);
}

static size_t journal_count(void *ctx)
{
    const lc_traced_t *traced = ctx;
    return traced->journal.count(traced->journal.ctx);
}

static bool journal_at(void *ctx, size_t index, lc_journal_entry_t *out)
{
    const lc_traced_t *traced = ctx;
    return traced->journal.at(traced->journal.ctx, index, out);
}

lc_command_journal_port_t lc_traced_journal(lc_traced_t *traced,
                                            const lc_command_journal_port_t *journal)
{
    traced->journal = *journal;
    return (lc_command_journal_port_t){
        .ctx = traced,
        .healthy = journal_healthy,
        .seen_message = journal_seen_message,
        .find = journal_find,
        .claim = journal_claim,
        .remember_message = journal_remember_message,
        .complete = journal_complete,
        .mark_delivered = journal_mark_delivered,
        .count = journal_count,
        .at = journal_at,
    };
}

/* ---- The bus ---- */

static const char *unlock_result_name(lc_unlock_result_t result)
{
    switch (result) {
    case LC_UNLOCK_ACKNOWLEDGED:
        return "acknowledged";
    case LC_UNLOCK_NOT_SENT:
        return "not_sent";
    case LC_UNLOCK_REFUSED:
        return "refused";
    case LC_UNLOCK_OUTCOME_UNKNOWN:
    default:
        return "outcome_unknown";
    }
}

static bool bus_apply_profile(void *ctx, const lc_hardware_profile_t *profile)
{
    const lc_traced_t *traced = ctx;
    return traced->bus.apply_profile(traced->bus.ctx, profile);
}

static lc_unlock_observation_t bus_unlock(void *ctx, lc_target_t target)
{
    lc_traced_t *traced = ctx;
    lc_span_t *span = lc_tracer_begin(&traced->tracer, "rs485 unlock", LC_SPAN_INTERNAL, NULL, 0);
    lc_span_number(span, LC_ATTR_BOARD_ADDRESS, target.board);
    lc_span_number(span, LC_ATTR_COMPARTMENT_ADDRESS, target.address);
    lc_span_number(span, LC_ATTR_COMPARTMENT_NUMBER, target.compartment_number);

    const lc_unlock_observation_t observation =
        traced->bus.unlock_compartment(traced->bus.ctx, target);

    lc_span_text(span, LC_ATTR_UNLOCK_RESULT, unlock_result_name(observation.result));
    if (observation.result != LC_UNLOCK_ACKNOWLEDGED) {
        lc_span_fail(span);
    }
    lc_tracer_end(&traced->tracer);
    return observation;
}

static bool bus_read_states(void *ctx, uint8_t board, const uint8_t *addresses, size_t count,
                            lc_door_t *out)
{
    const lc_traced_t *traced = ctx;
    return traced->bus.read_compartment_states(traced->bus.ctx, board, addresses, count, out);
}

static lc_bus_state_t bus_connection_state(void *ctx)
{
    const lc_traced_t *traced = ctx;
    return traced->bus.connection_state(traced->bus.ctx);
}

lc_locker_bus_port_t lc_traced_bus(lc_traced_t *traced, const lc_locker_bus_port_t *bus)
{
    traced->bus = *bus;
    return (lc_locker_bus_port_t){
        .ctx = traced,
        .apply_profile = bus_apply_profile,
        .unlock_compartment = bus_unlock,
        .read_compartment_states = bus_read_states,
        .connection_state = bus_connection_state,
    };
}

/* ---- Outbound messages ---- */

static void set_topic(const lc_traced_t *traced, lc_span_t *span, const char *topic)
{
    lc_span_text(span, LC_ATTR_MESSAGING_SYSTEM, "mqtt");
    lc_span_text(span, LC_ATTR_DESTINATION, topic);
    if (traced->locker_uuid[0] != '\0') {
        lc_span_text(span, LC_ATTR_LOCKER_UUID, traced->locker_uuid);
    }
}

static lc_span_t *begin_publish(lc_traced_t *traced, const char *topic, const char *transaction_id)
{
    char name[LC_SPAN_NAME_MAX + 1];
    /* A late event or a replayed response joins the trace of its command. */
    const lc_trace_context_t *parent = lc_tracer_current(&traced->tracer) == NULL
                                           ? lc_tracer_recall(&traced->tracer, transaction_id)
                                           : NULL;

    snprintf(name, sizeof(name), "mqtt publish %s", topic);
    lc_span_t *span = lc_tracer_begin(&traced->tracer, name, LC_SPAN_PRODUCER, parent, 0);
    set_topic(traced, span, topic);
    if (transaction_id[0] != '\0') {
        lc_span_text(span, LC_ATTR_TRANSACTION_ID, transaction_id);
    }
    return span;
}

static lc_publish_id_t end_publish(lc_traced_t *traced, lc_span_t *span, lc_publish_id_t id)
{
    if (id == LC_PUBLISH_REFUSED) {
        lc_span_fail(span);
        lc_tracer_end(&traced->tracer);
    } else {
        lc_tracer_end_on_publish(&traced->tracer, id);
    }
    return id;
}

static lc_publish_id_t out_response(void *ctx, const lc_command_result_t *result)
{
    lc_traced_t *traced = ctx;
    if (result->error != LC_ERROR_NONE) {
        lc_span_t *root = lc_tracer_root(&traced->tracer);
        lc_span_text(root, LC_ATTR_ERROR_CODE, traced->error_code(result->error));
        lc_span_fail(root);
    }
    lc_span_t *span = begin_publish(traced, traced->response_topic, result->transaction_id);
    lc_span_text(span, LC_ATTR_ACTION, result->action_name);
    return end_publish(traced, span,
                       traced->outbound.command_response(traced->outbound.ctx, result));
}

static lc_publish_id_t out_heartbeat(void *ctx, uint32_t uptime_seconds, bool bus_connected)
{
    const lc_traced_t *traced = ctx;
    return traced->outbound.heartbeat(traced->outbound.ctx, uptime_seconds, bus_connected);
}

static lc_publish_id_t out_snapshot(void *ctx, const lc_compartment_state_t *states, size_t count)
{
    const lc_traced_t *traced = ctx;
    return traced->outbound.compartment_snapshot(traced->outbound.ctx, states, count);
}

static lc_publish_id_t out_open_detection(void *ctx, const lc_open_detection_t *event)
{
    lc_traced_t *traced = ctx;
    lc_span_t *span = begin_publish(traced, traced->event_topic, event->transaction_id);
    lc_span_text(span, LC_ATTR_EVENT,
                 event->opened ? "compartment_open_detected" : "compartment_open_failed");
    lc_span_number(span, LC_ATTR_COMPARTMENT_NUMBER, event->compartment_number);
    return end_publish(traced, span,
                       traced->outbound.open_detection(traced->outbound.ctx, event));
}

static lc_publish_id_t out_uncommanded_open(void *ctx, const lc_uncommanded_open_t *event)
{
    lc_traced_t *traced = ctx;
    lc_span_t *span = begin_publish(traced, traced->event_topic, "");
    lc_span_text(span, LC_ATTR_EVENT, "compartment_uncommanded_open");
    lc_span_number(span, LC_ATTR_COMPARTMENT_NUMBER, event->compartment_number);
    return end_publish(traced, span,
                       traced->outbound.uncommanded_open(traced->outbound.ctx, event));
}

static lc_publish_id_t out_connection_offline(void *ctx, lc_offline_reason_t reason)
{
    const lc_traced_t *traced = ctx;
    return traced->outbound.connection_offline(traced->outbound.ctx, reason);
}

lc_outbound_port_t lc_traced_outbound(lc_traced_t *traced, const lc_outbound_port_t *outbound)
{
    traced->outbound = *outbound;
    return (lc_outbound_port_t){
        .ctx = traced,
        .command_response = out_response,
        .heartbeat = out_heartbeat,
        .compartment_snapshot = out_snapshot,
        .open_detection = out_open_detection,
        .uncommanded_open = out_uncommanded_open,
        .connection_offline = out_connection_offline,
    };
}

/* ---- The command ---- */

void lc_traced_command_begin(lc_traced_t *traced, const lc_command_t *command)
{
    char name[LC_SPAN_NAME_MAX + 1];

    snprintf(name, sizeof(name), "mqtt process %s", traced->command_topic);
    lc_span_t *span = lc_tracer_begin(&traced->tracer, name, LC_SPAN_CONSUMER,
                                      command->has_trace ? &command->trace : NULL, command->received_us);
    set_topic(traced, span, traced->command_topic);
    if (command->message_id[0] != '\0') {
        lc_span_text(span, LC_ATTR_MESSAGE_ID, command->message_id);
    }
    lc_span_text(span, LC_ATTR_TRANSACTION_ID, command->transaction_id);
    lc_span_text(span, LC_ATTR_ACTION, command->action_name);
    if (command->action == LC_ACTION_OPEN_COMPARTMENT) {
        lc_span_number(span, LC_ATTR_COMPARTMENT_NUMBER, command->compartment_number);
    }
    lc_tracer_remember(&traced->tracer, command->transaction_id);

    /* From the arrival of the message to this call: the owner task was busy. */
    (void)lc_tracer_begin(&traced->tracer, "owner queue wait", LC_SPAN_INTERNAL, NULL,
                          command->received_us);
    lc_tracer_end(&traced->tracer);
}

void lc_traced_command_end(lc_traced_t *traced)
{
    lc_tracer_end(&traced->tracer);
}
