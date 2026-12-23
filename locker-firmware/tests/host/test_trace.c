#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "cJSON.h"
#include "fakes/app_fixture.h"
#include "fakes/emitted.h"
#include "lc_mqtt_codec/codec.h"
#include "lc_trace/log_record.h"
#include "lc_trace/otlp.h"
#include "lc_trace/traced_ports.h"
#include "unity.h"

/* Tracing around the application, which runs over its usual fakes (ADR-0092). */

#define SPANS_MAX 32
#define PARENT "00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"

static lc_traced_t traced;
static lc_ring_t ring;
static lc_span_t memory[SPANS_MAX];
static lc_tracer_memory_t tracer_memory;
static lc_span_t taken[SPANS_MAX];
static size_t taken_count;
static int64_t time_us;
static uint8_t next_random;
static int locked;
static char document[32768];

static int64_t now_us(void *ctx)
{
    (void)ctx;
    return time_us += 10;
}

static void fill_random(void *ctx, void *out, size_t length)
{
    (void)ctx;
    memset(out, ++next_random, length);
}

static void take_lock(void *ctx)
{
    (void)ctx;
    TEST_ASSERT_EQUAL_INT(1, ++locked);
}

static void give_lock(void *ctx)
{
    (void)ctx;
    TEST_ASSERT_EQUAL_INT(0, --locked);
}

static void start_tracer(size_t capacity)
{
    const lc_tracer_source_t source = {
        .now_us = now_us, .random = fill_random, .lock = take_lock, .unlock = give_lock};

    time_us = 1000;
    next_random = 0;
    locked = 0;
    taken_count = 0;
    lc_ring_init(&ring, memory, sizeof(memory[0]), capacity);
    memset(&traced, 0, sizeof(traced));
    lc_tracer_init(&traced.tracer, &tracer_memory, &ring, &source);
    snprintf(traced.command_topic, sizeof(traced.command_topic), "locker/u/command");
    snprintf(traced.response_topic, sizeof(traced.response_topic), "locker/u/response");
    snprintf(traced.event_topic, sizeof(traced.event_topic), "locker/u/event");
    snprintf(traced.locker_uuid, sizeof(traced.locker_uuid), "%s", "locker-uuid");
    traced.error_code = lc_mqtt_error_code;
}

/* The application of the fixture with every traced port between it and the fakes. */
static void wrap_ports(void)
{
    fx_app.ports.bus = lc_traced_bus(&traced, &fx_app.ports.bus);
    fx_app.ports.journal = lc_traced_journal(&traced, &fx_app.ports.journal);
    fx_app.ports.outbound = lc_traced_outbound(&traced, &fx_app.ports.outbound);
}

void setUp(void)
{
    fx_init();
    start_tracer(SPANS_MAX);
    wrap_ports();
    fx_configure();
    /* The fixture acknowledged its own messages; the tracer has to hear it too. */
    for (size_t i = 0; i < fx_outbound.id_count; ++i) {
        lc_tracer_publish_result(&traced.tracer, fx_outbound.ids[i], true);
    }
    (void)lc_ring_take(&ring, taken, SPANS_MAX);
}

void tearDown(void)
{
}

static void handle(const lc_command_t *command)
{
    lc_traced_command_begin(&traced, command);
    lc_app_handle_command(&fx_app, command);
    lc_traced_command_end(&traced);
}

/* What the owner task does with the broker's answers. */
static void settle(bool acknowledged)
{
    for (size_t i = fx_outbound.acknowledged; i < fx_outbound.id_count; ++i) {
        lc_tracer_publish_result(&traced.tracer, fx_outbound.ids[i], acknowledged);
    }
    fx_acknowledge_all();
}

static void take_spans(void)
{
    taken_count = lc_ring_take(&ring, taken, SPANS_MAX);
}

static const lc_span_t *span_named(const char *name)
{
    for (size_t i = 0; i < taken_count; ++i) {
        if (strcmp(taken[i].name, name) == 0) {
            return &taken[i];
        }
    }
    TEST_FAIL_MESSAGE(name);
    return NULL;
}

static const char *text_of(const lc_span_t *span, const char *key)
{
    for (size_t i = 0; i < span->attribute_count; ++i) {
        if (span->attributes[i].is_text && strcmp(span->attributes[i].key, key) == 0) {
            return span->text + span->attributes[i].text_at;
        }
    }
    return "(none)";
}

static int64_t number_of(const lc_span_t *span, const char *key)
{
    for (size_t i = 0; i < span->attribute_count; ++i) {
        if (!span->attributes[i].is_text && strcmp(span->attributes[i].key, key) == 0) {
            return span->attributes[i].number;
        }
    }
    return -1;
}

static void assert_child(const lc_span_t *child, const lc_trace_context_t *parent)
{
    TEST_ASSERT_TRUE_MESSAGE(child->has_parent, child->name);
    TEST_ASSERT_EQUAL_MEMORY(parent->trace_id, child->context.trace_id, LC_TRACE_ID_BYTES);
    TEST_ASSERT_EQUAL_MEMORY(parent->span_id, child->parent_id, LC_SPAN_ID_BYTES);
    TEST_ASSERT_TRUE(memcmp(child->context.span_id, child->parent_id, LC_SPAN_ID_BYTES) != 0);
}

static lc_command_t open_with_trace(const char *transaction_id, const char *message_id)
{
    lc_command_t command = fx_open(transaction_id, message_id, 1);
    command.has_trace = lc_traceparent_parse(PARENT, &command.trace);
    TEST_ASSERT_TRUE(command.has_trace);
    command.received_us = 500;
    return command;
}

/* ---- The wire ---- */

void test_S9_H01_a_traceparent_is_read_and_written_as_w3c_defines_it(void)
{
    static const char *const BAD[] = {
        "",
        "00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331",
        "01-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01",
        "00-0AF7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01",
        "00-0af7651916cd43dd8448eb211c80319c-b7ad6b716920333g-01",
        "00-0af7651916cd43dd8448eb211c80319c_b7ad6b7169203331-01",
        "00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331_01",
        "00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-0x",
        "00-00000000000000000000000000000000-b7ad6b7169203331-01",
        "00-0af7651916cd43dd8448eb211c80319c-0000000000000000-01",
        "00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01-",
    };
    lc_trace_context_t context;
    char text[LC_TRACEPARENT_SIZE];

    TEST_ASSERT_TRUE(lc_traceparent_parse(PARENT, &context));
    TEST_ASSERT_TRUE(context.sampled);
    lc_traceparent_format(&context, text);
    TEST_ASSERT_EQUAL_STRING(PARENT, text);

    context.sampled = false;
    lc_traceparent_format(&context, text);
    TEST_ASSERT_EQUAL_STRING("-00", text + strlen(text) - 3);
    TEST_ASSERT_TRUE(lc_traceparent_parse(text, &context));
    TEST_ASSERT_FALSE(context.sampled);

    for (size_t i = 0; i < sizeof(BAD) / sizeof(BAD[0]); ++i) {
        TEST_ASSERT_FALSE_MESSAGE(lc_traceparent_parse(BAD[i], &context), BAD[i]);
    }
}

static bool decode(const char *traceparent_member, lc_command_t *out)
{
    char json[512];
    int length = snprintf(json, sizeof(json),
                          "{\"message_id\":\"m\",\"transaction_id\":\"t\",%s"
                          "\"action\":\"open_compartment\",\"timestamp\":\"2026-04-14T19:30:00Z\","
                          "\"data\":{\"compartment_number\":3}}",
                          traceparent_member);
    return lc_mqtt_decode_command(json, (size_t)length, out);
}

void test_S9_H02_a_command_runs_the_same_with_a_good_a_bad_or_no_traceparent(void)
{
    static const char *const NO_TRACE[] = {
        "", "\"traceparent\":\"nonsense\",", "\"traceparent\":7,", "\"traceparent\":null,"};
    lc_command_t command;

    TEST_ASSERT_TRUE(decode("\"traceparent\":\"" PARENT "\",", &command));
    TEST_ASSERT_TRUE(command.has_trace);
    TEST_ASSERT_EQUAL_HEX8(0x0A, command.trace.trace_id[0]);
    TEST_ASSERT_EQUAL_INT(LC_ERROR_NONE, command.defect);

    for (size_t i = 0; i < sizeof(NO_TRACE) / sizeof(NO_TRACE[0]); ++i) {
        TEST_ASSERT_TRUE(decode(NO_TRACE[i], &command));
        TEST_ASSERT_FALSE(command.has_trace);
        TEST_ASSERT_EQUAL_INT(LC_ERROR_NONE, command.defect);
        TEST_ASSERT_EQUAL_UINT16(3, command.compartment_number);
    }
}

void test_S9_H03_responses_and_events_carry_a_traceparent_only_when_there_is_one(void)
{
    static const uint8_t RANDOM[16] = {1, 2, 3};
    lc_mqtt_envelope_t envelope;
    lc_command_result_t result = {.transaction_id = "t", .action_name = "open_compartment"};
    const lc_open_detection_t event = {
        .compartment_number = 1, .transaction_id = "t", .opened = true, .detection_ms = 5};

    lc_mqtt_envelope(RANDOM, 1776195060, &envelope);
    TEST_ASSERT_TRUE(lc_mqtt_encode_response(&result, &envelope, document, sizeof(document)) > 0);
    TEST_ASSERT_NULL(strstr(document, "traceparent"));

    snprintf(envelope.traceparent, sizeof(envelope.traceparent), "%s", PARENT);
    TEST_ASSERT_TRUE(lc_mqtt_encode_response(&result, &envelope, document, sizeof(document)) > 0);
    cJSON *message = emit_message("payloads/response-command-success.json", document);
    TEST_ASSERT_EQUAL_STRING(PARENT, emitted_string(message, "traceparent"));
    cJSON_Delete(message);

    TEST_ASSERT_TRUE(
        lc_mqtt_encode_open_detection(&event, &envelope, document, sizeof(document)) > 0);
    message = emit_message("payloads/event-compartment-open-detected.json", document);
    TEST_ASSERT_EQUAL_STRING(PARENT, emitted_string(message, "traceparent"));
    cJSON_Delete(message);
}

/* ---- Spans of a command ---- */

void test_S9_H04_one_open_gives_one_trace_that_continues_the_backends(void)
{
    const lc_command_t command = open_with_trace("t1", "m1");

    handle(&command);
    settle(true);
    take_spans();

    const lc_span_t *root = span_named("mqtt process locker/u/command");
    assert_child(root, &command.trace);
    TEST_ASSERT_EQUAL_INT(LC_SPAN_CONSUMER, root->kind);
    TEST_ASSERT_EQUAL_INT64(500, root->start_us);
    TEST_ASSERT_FALSE(root->failed);
    TEST_ASSERT_EQUAL_STRING("mqtt", text_of(root, LC_ATTR_MESSAGING_SYSTEM));
    TEST_ASSERT_EQUAL_STRING("locker-uuid", text_of(root, LC_ATTR_LOCKER_UUID));
    TEST_ASSERT_EQUAL_STRING("m1", text_of(root, LC_ATTR_MESSAGE_ID));
    TEST_ASSERT_EQUAL_STRING("t1", text_of(root, LC_ATTR_TRANSACTION_ID));
    TEST_ASSERT_EQUAL_STRING("open_compartment", text_of(root, LC_ATTR_ACTION));
    TEST_ASSERT_EQUAL_INT64(1, number_of(root, LC_ATTR_COMPARTMENT_NUMBER));

    static const char *const CHILDREN[] = {"owner queue wait", "journal claim", "rs485 unlock",
                                           "journal complete", "mqtt publish locker/u/response"};
    int64_t previous = 0;
    for (size_t i = 0; i < sizeof(CHILDREN) / sizeof(CHILDREN[0]); ++i) {
        const lc_span_t *child = span_named(CHILDREN[i]);
        assert_child(child, &root->context);
        TEST_ASSERT_TRUE(child->start_us > previous);
        TEST_ASSERT_TRUE(child->end_us > child->start_us);
        TEST_ASSERT_FALSE(child->failed);
        previous = child->start_us;
    }
    TEST_ASSERT_EQUAL_UINT(6, taken_count);

    const lc_span_t *unlock = span_named("rs485 unlock");
    TEST_ASSERT_EQUAL_INT64(1, number_of(unlock, LC_ATTR_BOARD_ADDRESS));
    TEST_ASSERT_EQUAL_INT64(0, number_of(unlock, LC_ATTR_COMPARTMENT_ADDRESS));
    TEST_ASSERT_EQUAL_STRING("acknowledged", text_of(unlock, LC_ATTR_UNLOCK_RESULT));
    /* The message stays "on its way" until the broker has it. */
    TEST_ASSERT_TRUE(span_named("mqtt publish locker/u/response")->end_us > root->end_us);
}

/* The safety property: tracing calls the bus once, with the same target, and changes no answer. */
void test_S9_H05_tracing_changes_no_unlock_and_no_result(void)
{
    static const struct {
        lc_unlock_result_t result;
        const char *name;
        lc_error_t error;
    } CASES[] = {
        {LC_UNLOCK_ACKNOWLEDGED, "acknowledged", LC_ERROR_NONE},
        {LC_UNLOCK_NOT_SENT, "not_sent", LC_ERROR_HARDWARE_ERROR},
        {LC_UNLOCK_OUTCOME_UNKNOWN, "outcome_unknown", LC_ERROR_HARDWARE_ERROR},
        {LC_UNLOCK_REFUSED, "refused", LC_ERROR_NONE},
    };

    for (size_t i = 0; i < sizeof(CASES) / sizeof(CASES[0]); ++i) {
        lc_command_result_t results[2];
        for (int with_tracing = 0; with_tracing < 2; ++with_tracing) {
            fx_init();
            start_tracer(SPANS_MAX);
            if (with_tracing) {
                wrap_ports();
            }
            fx_configure();
            fx_bus.unlock_result = CASES[i].result;
            const lc_command_t command = fx_open("t1", "m1", 2);
            handle(&command);

            TEST_ASSERT_EQUAL_UINT(1, fx_bus.unlock_count);
            TEST_ASSERT_EQUAL_UINT8(1, fx_bus.last_target.board);
            TEST_ASSERT_EQUAL_UINT8(1, fx_bus.last_target.address);
            TEST_ASSERT_TRUE(fake_trace_first("journal.claim") < fake_trace_first("bus.unlock"));
            memset(&results[with_tracing], 0, sizeof(results[0]));
            results[with_tracing] = *fake_outbound_last_response(&fx_outbound);
        }
        TEST_ASSERT_EQUAL_MEMORY(&results[0], &results[1], sizeof(results[0]));

        settle(true);
        take_spans();
        const lc_span_t *unlock = span_named("rs485 unlock");
        TEST_ASSERT_EQUAL_STRING(CASES[i].name, text_of(unlock, LC_ATTR_UNLOCK_RESULT));
        TEST_ASSERT_EQUAL_INT(CASES[i].result != LC_UNLOCK_ACKNOWLEDGED, unlock->failed);
    }
}

void test_S9_H06_later_messages_of_a_command_join_its_trace(void)
{
    const lc_command_t command = open_with_trace("t1", "m1");

    fx_bus.doors[0] = LC_DOOR_CLOSED;
    fx_bus.unlock_observed = LC_DOOR_UNKNOWN;
    handle(&command);
    settle(true);
    take_spans();
    const lc_trace_context_t root = span_named("mqtt process locker/u/command")->context;

    /* The door is seen open by a later poll, outside of any command. */
    fx_bus.doors[0] = LC_DOOR_OPEN;
    for (int i = 0; i < 20; ++i) {
        fx_advance(100);
        settle(true);
    }
    take_spans();
    const lc_span_t *event = span_named("mqtt publish locker/u/event");
    assert_child(event, &root);
    TEST_ASSERT_EQUAL_STRING("compartment_open_detected", text_of(event, LC_ATTR_EVENT));

    /* A door nobody asked to open starts a trace of its own. */
    const lc_uncommanded_open_t uncommanded = {.compartment_number = 2};
    (void)fx_app.ports.outbound.uncommanded_open(fx_app.ports.outbound.ctx, &uncommanded);
    lc_tracer_publish_result(&traced.tracer, fx_outbound.ids[fx_outbound.id_count - 1], true);
    take_spans();
    TEST_ASSERT_EQUAL_UINT(1, taken_count);
    TEST_ASSERT_FALSE(taken[0].has_parent);
    TEST_ASSERT_TRUE(taken[0].context.sampled);
}

void test_S9_H07_a_message_the_broker_did_not_take_and_a_failed_command_are_marked(void)
{
    lc_command_t command = fx_open("t1", "m1", 1);

    handle(&command);
    settle(false);
    take_spans();
    TEST_ASSERT_TRUE(span_named("mqtt publish locker/u/response")->failed);
    TEST_ASSERT_FALSE(span_named("mqtt process locker/u/command")->failed);

    fx_outbound.refuse[FAKE_RESPONSE] = 1;
    command = fx_open("t2", "m2", 99);
    handle(&command);
    take_spans();
    TEST_ASSERT_TRUE(span_named("mqtt publish locker/u/response")->failed);
    const lc_span_t *root = span_named("mqtt process locker/u/command");
    TEST_ASSERT_TRUE(root->failed);
    TEST_ASSERT_EQUAL_STRING("COMPARTMENT_NOT_FOUND", text_of(root, LC_ATTR_ERROR_CODE));

    fx_journal.fail_complete = true;
    command = fx_open("t3", "m3", 1);
    handle(&command);
    take_spans();
    TEST_ASSERT_TRUE(span_named("journal complete")->failed);
}

void test_S9_H08_polls_heartbeats_and_snapshots_make_no_span(void)
{
    fx_advance_acknowledging(FX_HEARTBEAT_SECONDS * 2000);
    lc_app_begin_closing(&fx_app);
    (void)fx_app.ports.outbound.connection_offline(fx_app.ports.outbound.ctx, LC_OFFLINE_SHUTDOWN);

    TEST_ASSERT_TRUE(fx_bus.read_count > 0);
    TEST_ASSERT_TRUE(fx_outbound.accepted[FAKE_HEARTBEAT] > 0);
    TEST_ASSERT_TRUE(fx_outbound.accepted[FAKE_SNAPSHOT] > 0);
    TEST_ASSERT_EQUAL_UINT(1, fx_outbound.accepted[FAKE_OFFLINE]);
    TEST_ASSERT_EQUAL_UINT(0, ring.count);
    /* The unwrapped calls still reach the port behind. */
    TEST_ASSERT_EQUAL_INT(fx_bus.state, fx_app.ports.bus.connection_state(fx_app.ports.bus.ctx));
}

void test_S9_H09_a_full_ring_loses_the_oldest_and_counts_them(void)
{
    uint32_t slots[3];
    uint32_t out[4];
    lc_ring_t numbers;

    lc_ring_init(&numbers, slots, sizeof(slots[0]), 3);
    for (uint32_t i = 1; i <= 5; ++i) {
        lc_ring_push(&numbers, &i);
    }
    TEST_ASSERT_EQUAL_UINT32(2, numbers.dropped);
    TEST_ASSERT_EQUAL_UINT(2, lc_ring_newest(&numbers, out, 2));
    TEST_ASSERT_EQUAL_UINT32(4, out[0]);
    TEST_ASSERT_EQUAL_UINT32(5, out[1]);
    TEST_ASSERT_EQUAL_UINT(2, lc_ring_take(&numbers, out, 2));
    TEST_ASSERT_EQUAL_UINT32(3, out[0]);
    TEST_ASSERT_EQUAL_UINT(1, lc_ring_take(&numbers, out, 4));
    TEST_ASSERT_EQUAL_UINT32(5, out[0]);
    TEST_ASSERT_EQUAL_UINT(0, lc_ring_take(&numbers, out, 4));
}

void test_S9_H10_a_trace_the_backend_does_not_sample_is_passed_on_but_not_recorded(void)
{
    lc_command_t command = open_with_trace("t1", "m1");
    command.trace.sampled = false;

    lc_traced_command_begin(&traced, &command);
    const lc_span_t *current = lc_tracer_current(&traced.tracer);
    TEST_ASSERT_FALSE(current->context.sampled);
    TEST_ASSERT_EQUAL_MEMORY(command.trace.trace_id, current->context.trace_id, LC_TRACE_ID_BYTES);
    lc_app_handle_command(&fx_app, &command);
    lc_traced_command_end(&traced);
    settle(true);

    TEST_ASSERT_EQUAL_UINT(1, fx_bus.unlock_count);
    TEST_ASSERT_EQUAL_UINT(0, ring.count);
}

/* ---- Limits of the tracer (beyond the catalogue) ---- */

void test_too_many_open_spans_are_counted_and_not_recorded(void)
{
    lc_tracer_t *tracer = &traced.tracer;
    size_t before = ring.count;

    for (int i = 0; i < LC_TRACER_DEPTH; ++i) {
        TEST_ASSERT_NOT_NULL(lc_tracer_begin(tracer, "in", LC_SPAN_INTERNAL, NULL, 0));
    }
    lc_span_t *too_deep = lc_tracer_begin(tracer, "too deep", LC_SPAN_INTERNAL, NULL, 0);
    TEST_ASSERT_NULL(too_deep);
    TEST_ASSERT_NULL(lc_tracer_current(tracer));
    lc_span_text(too_deep, "k", "v");
    lc_span_number(too_deep, "k", 1);
    lc_span_fail(too_deep);
    lc_tracer_remember(tracer, "t");
    TEST_ASSERT_NULL(lc_tracer_recall(tracer, "t"));
    lc_tracer_end_on_publish(tracer, 1);
    for (int i = 0; i < LC_TRACER_DEPTH; ++i) {
        lc_tracer_end(tracer);
    }
    TEST_ASSERT_NULL(lc_tracer_root(tracer));
    TEST_ASSERT_EQUAL_UINT(before + LC_TRACER_DEPTH, ring.count);
    /* One end too many changes nothing. */
    lc_tracer_end(tracer);
    lc_tracer_end_on_publish(tracer, 2);
    TEST_ASSERT_EQUAL_UINT(before + LC_TRACER_DEPTH, ring.count);
}

void test_a_publish_without_an_answer_gives_its_place_to_a_newer_one(void)
{
    for (uint32_t id = 1; id <= LC_TRACER_PUBLISHES + 1; ++id) {
        lc_span_t *span = lc_tracer_begin(&traced.tracer, "publish", LC_SPAN_PRODUCER, NULL, 0);
        lc_span_number(span, "id", id);
        lc_tracer_end_on_publish(&traced.tracer, id);
    }
    take_spans();
    TEST_ASSERT_EQUAL_UINT(1, taken_count);
    TEST_ASSERT_EQUAL_INT64(1, number_of(&taken[0], "id"));
    TEST_ASSERT_TRUE(taken[0].failed);

    /* An answer nobody waits for, such as that of a heartbeat, is ignored. */
    lc_tracer_publish_result(&traced.tracer, 1, true);
    TEST_ASSERT_EQUAL_UINT(0, ring.count);
}

/* ADR-0091: no unlock depends on PSRAM, where the memory of the tracer is. */
void test_an_unlock_survives_a_damaged_tracer_memory(void)
{
    memset(&tracer_memory, 0xFF, sizeof(tracer_memory));
    const lc_command_t command = fx_open("t1", "m1", 1);
    lc_traced_command_begin(&traced, &command);
    memset(&tracer_memory, 0xFF, sizeof(tracer_memory));
    lc_app_handle_command(&fx_app, &command);
    lc_traced_command_end(&traced);
    settle(true);

    TEST_ASSERT_EQUAL_UINT(1, fx_bus.unlock_count);
    TEST_ASSERT_EQUAL_INT(LC_ERROR_NONE, fake_outbound_last_response(&fx_outbound)->error);
}

void test_attributes_that_do_not_fit_are_left_out(void)
{
    static char big[LC_SPAN_TEXT_MAX];
    lc_span_t *span = lc_tracer_begin(&traced.tracer, "s", LC_SPAN_INTERNAL, NULL, 0);

    memset(big, 'x', sizeof(big) - 1);
    lc_span_text(span, "small", "v");
    lc_span_text(span, "big", big);
    TEST_ASSERT_EQUAL_UINT(1, span->attribute_count);
    TEST_ASSERT_EQUAL_STRING("v", text_of(span, "small"));
    for (int i = 0; i < 2 * LC_SPAN_ATTRIBUTES_MAX; ++i) {
        lc_span_number(span, "n", i);
        lc_span_text(span, "t", "");
    }
    TEST_ASSERT_EQUAL_UINT(LC_SPAN_ATTRIBUTES_MAX, span->attribute_count);
    lc_tracer_end(&traced.tracer);
}

/* ---- Export ---- */

static const lc_otlp_resource_t RESOURCE = {.service_name = "open-locker-firmware",
                                            .service_version = "1",
                                            .instance_id = "11111111-1111-1111-1111-111111111111",
                                            .unix_offset_us = 1776195060000000};

static const cJSON *path(const cJSON *node, const char *const *keys, size_t count)
{
    for (size_t i = 0; i < count; ++i) {
        node = cJSON_IsArray(node) ? cJSON_GetArrayItem(node, atoi(keys[i]))
                                   : cJSON_GetObjectItemCaseSensitive(node, keys[i]);
        TEST_ASSERT_NOT_NULL_MESSAGE(node, keys[i]);
    }
    return node;
}
#define PATH(node, ...)                                                                        \
    path(node, (const char *const[]){__VA_ARGS__},                                             \
         sizeof((const char *const[]){__VA_ARGS__}) / sizeof(char *))
#define TEXT(node, ...) (PATH(node, __VA_ARGS__)->valuestring)

void test_S9_H11_spans_are_written_as_otlp_json(void)
{
    const lc_command_t command = open_with_trace("t\"1", "m1");
    fx_bus.unlock_result = LC_UNLOCK_NOT_SENT;
    handle(&command);
    settle(true);
    take_spans();

    size_t length =
        lc_otlp_encode_spans(&RESOURCE, taken, taken_count, document, sizeof(document));
    TEST_ASSERT_EQUAL_UINT(strlen(document), length);
    cJSON *root = cJSON_Parse(document);
    TEST_ASSERT_NOT_NULL(root);

    const cJSON *resource = PATH(root, "resourceSpans", "0", "resource", "attributes");
    TEST_ASSERT_EQUAL_STRING("service.name", TEXT(resource, "0", "key"));
    TEST_ASSERT_EQUAL_STRING("open-locker-firmware", TEXT(resource, "0", "value", "stringValue"));
    TEST_ASSERT_EQUAL_STRING(RESOURCE.instance_id, TEXT(resource, "2", "value", "stringValue"));

    const cJSON *spans = PATH(root, "resourceSpans", "0", "scopeSpans", "0", "spans");
    TEST_ASSERT_EQUAL_INT((int)taken_count, cJSON_GetArraySize(spans));
    const cJSON *item;
    const cJSON *process = NULL;
    const cJSON *unlock = NULL;
    cJSON_ArrayForEach(item, spans)
    {
        const char *name = TEXT(item, "name");
        TEST_ASSERT_EQUAL_STRING("0af7651916cd43dd8448eb211c80319c", TEXT(item, "traceId"));
        TEST_ASSERT_EQUAL_UINT(16, strlen(TEXT(item, "spanId")));
        process = strcmp(name, "mqtt process locker/u/command") == 0 ? item : process;
        unlock = strcmp(name, "rs485 unlock") == 0 ? item : unlock;
    }
    TEST_ASSERT_EQUAL_STRING("b7ad6b7169203331", TEXT(process, "parentSpanId"));
    TEST_ASSERT_EQUAL_INT(5, PATH(process, "kind")->valueint);
    TEST_ASSERT_EQUAL_STRING("1776195060000500000", TEXT(process, "startTimeUnixNano"));
    TEST_ASSERT_EQUAL_STRING("t\"1", TEXT(process, "attributes", "4", "value", "stringValue"));
    TEST_ASSERT_EQUAL_INT(2, PATH(unlock, "status", "code")->valueint);
    TEST_ASSERT_EQUAL_STRING("1", TEXT(unlock, "attributes", "0", "value", "intValue"));
    cJSON_Delete(root);

    /* A document that does not fit is reported, not cut. */
    TEST_ASSERT_EQUAL_UINT(
        0, lc_otlp_encode_spans(&RESOURCE, taken, taken_count, document, length));
}

void test_S9_H12_log_lines_are_written_as_otlp_json_with_their_trace(void)
{
    static const struct {
        lc_log_severity_t severity;
        const char *text;
    } SEVERITIES[] = {
        {LC_LOG_ERROR, "ERROR"}, {LC_LOG_WARN, "WARN"}, {LC_LOG_INFO, "INFO"}, {LC_LOG_DEBUG, "DEBUG"}};
    lc_log_record_t logs[4];
    lc_otlp_resource_t resource = RESOURCE;

    memset(logs, 0, sizeof(logs));
    for (size_t i = 0; i < 4; ++i) {
        logs[i].severity = SEVERITIES[i].severity;
        logs[i].time_us = (int64_t)i;
        snprintf(logs[i].body, sizeof(logs[i].body), "tag: line \"%u\"", (unsigned)i);
    }
    logs[1].has_context = lc_traceparent_parse(PARENT, &logs[1].context);
    resource.instance_id = "";

    size_t length = lc_otlp_encode_logs(&resource, logs, 4, document, sizeof(document));
    TEST_ASSERT_TRUE(length > 0);
    cJSON *root = cJSON_Parse(document);
    TEST_ASSERT_NOT_NULL(root);
    TEST_ASSERT_EQUAL_INT(
        2, cJSON_GetArraySize(PATH(root, "resourceLogs", "0", "resource", "attributes")));
    const cJSON *records = PATH(root, "resourceLogs", "0", "scopeLogs", "0", "logRecords");
    for (int i = 0; i < 4; ++i) {
        const cJSON *record = cJSON_GetArrayItem(records, i);
        TEST_ASSERT_EQUAL_STRING(SEVERITIES[i].text, TEXT(record, "severityText"));
        TEST_ASSERT_EQUAL_INT((int)SEVERITIES[i].severity, PATH(record, "severityNumber")->valueint);
        TEST_ASSERT_EQUAL_STRING(logs[i].body, TEXT(record, "body", "stringValue"));
    }
    TEST_ASSERT_EQUAL_STRING("1776195060000001000",
                             TEXT(records, "1", "timeUnixNano"));
    TEST_ASSERT_EQUAL_STRING("b7ad6b7169203331", TEXT(records, "1", "spanId"));
    TEST_ASSERT_NULL(cJSON_GetObjectItemCaseSensitive(cJSON_GetArrayItem(records, 0), "traceId"));
    cJSON_Delete(root);
    TEST_ASSERT_EQUAL_UINT(0, lc_otlp_encode_logs(&resource, logs, 4, document, length));
}

void test_S9_H13_an_esp_idf_log_line_is_read_and_made_safe(void)
{
    static const struct {
        const char *line;
        lc_log_severity_t severity;
        const char *body;
    } CASES[] = {
        {"I (1234) owner: ready\n", LC_LOG_INFO, "owner: ready"},
        {"W (1) a: b\r\n", LC_LOG_WARN, "a: b"},
        {"E (99) a: b (c) d\n", LC_LOG_ERROR, "a: b (c) d"},
        {"D (1) a: b", LC_LOG_DEBUG, "a: b"},
        {"V (1) a: b", LC_LOG_DEBUG, "a: b"},
        {"wifi:state: init\n", LC_LOG_INFO, "wifi:state: init"},
        {"E (no end", LC_LOG_INFO, "E (no end"},
        {"I (1) ssid: K\xC3\xBC\x01", LC_LOG_INFO, "ssid: K???"},
    };
    static char longest[2 * LC_LOG_BODY_MAX];
    lc_log_record_t record;

    for (size_t i = 0; i < sizeof(CASES) / sizeof(CASES[0]); ++i) {
        TEST_ASSERT_TRUE(lc_log_parse(CASES[i].line, &record));
        TEST_ASSERT_EQUAL_INT(CASES[i].severity, record.severity);
        TEST_ASSERT_EQUAL_STRING(CASES[i].body, record.body);
    }
    TEST_ASSERT_FALSE(lc_log_parse("", &record));
    TEST_ASSERT_FALSE(lc_log_parse("\n", &record));

    memset(longest, 'x', sizeof(longest) - 1);
    TEST_ASSERT_TRUE(lc_log_parse(longest, &record));
    TEST_ASSERT_EQUAL_UINT(LC_LOG_BODY_MAX, strlen(record.body));
}

void test_S9_H14_data_waits_for_a_collector_and_is_given_up_only_when_it_is_refused(void)
{
    static const int RETRY[] = {0, 408, 429, 502, 503, 504};
    static const int REFUSED[] = {301, 400, 401, 403, 404, 413, 500};
    char url[64];

    TEST_ASSERT_EQUAL_INT(LC_OTLP_DELIVERED, lc_otlp_outcome(200));
    TEST_ASSERT_EQUAL_INT(LC_OTLP_DELIVERED, lc_otlp_outcome(204));
    for (size_t i = 0; i < sizeof(RETRY) / sizeof(RETRY[0]); ++i) {
        TEST_ASSERT_EQUAL_INT(LC_OTLP_RETRY, lc_otlp_outcome(RETRY[i]));
    }
    /* One batch that the collector never takes must not stop the export for good. */
    for (size_t i = 0; i < sizeof(REFUSED) / sizeof(REFUSED[0]); ++i) {
        TEST_ASSERT_EQUAL_INT(LC_OTLP_REFUSED, lc_otlp_outcome(REFUSED[i]));
    }

    TEST_ASSERT_EQUAL_UINT32(5000, lc_otlp_backoff_ms(1));
    TEST_ASSERT_EQUAL_UINT32(10000, lc_otlp_backoff_ms(2));
    TEST_ASSERT_EQUAL_UINT32(300000, lc_otlp_backoff_ms(7));
    TEST_ASSERT_EQUAL_UINT32(300000, lc_otlp_backoff_ms(4000000000u));

    TEST_ASSERT_TRUE(lc_otlp_url("https://c.example/otlp//", "/v1/logs", url, sizeof(url)));
    TEST_ASSERT_EQUAL_STRING("https://c.example/otlp/v1/logs", url);
    TEST_ASSERT_FALSE(lc_otlp_url("https://c.example", "/v1/logs", url, 20));
}

int main(void)
{
    UNITY_BEGIN();
    RUN_TEST(test_S9_H01_a_traceparent_is_read_and_written_as_w3c_defines_it);
    RUN_TEST(test_S9_H02_a_command_runs_the_same_with_a_good_a_bad_or_no_traceparent);
    RUN_TEST(test_S9_H03_responses_and_events_carry_a_traceparent_only_when_there_is_one);
    RUN_TEST(test_S9_H04_one_open_gives_one_trace_that_continues_the_backends);
    RUN_TEST(test_S9_H05_tracing_changes_no_unlock_and_no_result);
    RUN_TEST(test_S9_H06_later_messages_of_a_command_join_its_trace);
    RUN_TEST(test_S9_H07_a_message_the_broker_did_not_take_and_a_failed_command_are_marked);
    RUN_TEST(test_S9_H08_polls_heartbeats_and_snapshots_make_no_span);
    RUN_TEST(test_S9_H09_a_full_ring_loses_the_oldest_and_counts_them);
    RUN_TEST(test_S9_H10_a_trace_the_backend_does_not_sample_is_passed_on_but_not_recorded);
    RUN_TEST(test_too_many_open_spans_are_counted_and_not_recorded);
    RUN_TEST(test_a_publish_without_an_answer_gives_its_place_to_a_newer_one);
    RUN_TEST(test_an_unlock_survives_a_damaged_tracer_memory);
    RUN_TEST(test_attributes_that_do_not_fit_are_left_out);
    RUN_TEST(test_S9_H11_spans_are_written_as_otlp_json);
    RUN_TEST(test_S9_H12_log_lines_are_written_as_otlp_json_with_their_trace);
    RUN_TEST(test_S9_H13_an_esp_idf_log_line_is_read_and_made_safe);
    RUN_TEST(test_S9_H14_data_waits_for_a_collector_and_is_given_up_only_when_it_is_refused);
    return UNITY_END();
}
