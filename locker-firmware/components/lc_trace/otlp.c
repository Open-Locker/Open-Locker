#include "lc_trace/otlp.h"

#include <inttypes.h>
#include <stdio.h>
#include <string.h>

#include "lc_domain/json_writer.h"

#define BACKOFF_FIRST_MS 5000u
#define BACKOFF_MAX_MS 300000u
#define STATUS_CODE_ERROR 2

static void hex_member(lc_json_writer_t *writer, const char *key, bool first, const uint8_t *bytes,
                       size_t length)
{
    char text[2 * LC_TRACE_ID_BYTES + 1];

    lc_trace_hex(bytes, length, text);
    lc_json_key(writer, key, first);
    lc_json_string(writer, text);
}

/* A 64-bit integer is a string in OTLP JSON. */
static void integer_member(lc_json_writer_t *writer, const char *key, bool first, int64_t value)
{
    char text[24];

    snprintf(text, sizeof(text), "%" PRId64, value);
    lc_json_key(writer, key, first);
    lc_json_string(writer, text);
}

static void time_member(lc_json_writer_t *writer, const char *key, bool first,
                        const lc_otlp_resource_t *resource, int64_t monotonic_us)
{
    integer_member(writer, key, first, (monotonic_us + resource->unix_offset_us) * 1000);
}

static void text_attribute(lc_json_writer_t *writer, bool first, const char *key, const char *value)
{
    lc_json_raw(writer, first ? "{" : ",{");
    lc_json_key(writer, "key", true);
    lc_json_string(writer, key);
    lc_json_raw(writer, ",\"value\":{");
    lc_json_key(writer, "stringValue", true);
    lc_json_string(writer, value);
    lc_json_raw(writer, "}}");
}

static void number_attribute(lc_json_writer_t *writer, bool first, const char *key, int64_t value)
{
    lc_json_raw(writer, first ? "{" : ",{");
    lc_json_key(writer, "key", true);
    lc_json_string(writer, key);
    lc_json_raw(writer, ",\"value\":{");
    integer_member(writer, "intValue", true, value);
    lc_json_raw(writer, "}}");
}

/* `{"resource<Kind>":[{"resource":{...},"scope<Kind>":[{"scope":{...},"<records>":[` */
static void begin_document(lc_json_writer_t *writer, char *out, size_t capacity,
                           const lc_otlp_resource_t *resource, const char *resource_key,
                           const char *scope_key, const char *records_key)
{
    lc_json_begin(writer, out, capacity);
    lc_json_raw(writer, "{");
    lc_json_key(writer, resource_key, true);
    lc_json_raw(writer, "[{\"resource\":{\"attributes\":[");
    text_attribute(writer, true, "service.name", resource->service_name);
    text_attribute(writer, false, "service.version", resource->service_version);
    if (resource->instance_id[0] != '\0') {
        text_attribute(writer, false, "service.instance.id", resource->instance_id);
    }
    lc_json_raw(writer, "]},");
    lc_json_key(writer, scope_key, true);
    lc_json_raw(writer, "[{\"scope\":{\"name\":\"open-locker\"},");
    lc_json_key(writer, records_key, true);
    lc_json_raw(writer, "[");
}

static size_t end_document(lc_json_writer_t *writer)
{
    lc_json_raw(writer, "]}]}]}");
    return lc_json_finish(writer);
}

static void encode_span(lc_json_writer_t *writer, const lc_otlp_resource_t *resource,
                        const lc_span_t *span)
{
    lc_json_raw(writer, "{");
    hex_member(writer, "traceId", true, span->context.trace_id, LC_TRACE_ID_BYTES);
    hex_member(writer, "spanId", false, span->context.span_id, LC_SPAN_ID_BYTES);
    if (span->has_parent) {
        hex_member(writer, "parentSpanId", false, span->parent_id, LC_SPAN_ID_BYTES);
    }
    lc_json_key(writer, "name", false);
    lc_json_string(writer, span->name);
    lc_json_key(writer, "kind", false);
    lc_json_unsigned(writer, (uint64_t)span->kind);
    time_member(writer, "startTimeUnixNano", false, resource, span->start_us);
    time_member(writer, "endTimeUnixNano", false, resource, span->end_us);
    lc_json_raw(writer, ",\"attributes\":[");
    for (size_t i = 0; i < span->attribute_count; ++i) {
        const lc_span_attribute_t *attribute = &span->attributes[i];
        if (attribute->is_text) {
            text_attribute(writer, i == 0, attribute->key, span->text + attribute->text_at);
        } else {
            number_attribute(writer, i == 0, attribute->key, attribute->number);
        }
    }
    lc_json_raw(writer, "],\"status\":{");
    if (span->failed) {
        lc_json_key(writer, "code", true);
        lc_json_unsigned(writer, STATUS_CODE_ERROR);
    }
    lc_json_raw(writer, "}}");
}

size_t lc_otlp_encode_spans(const lc_otlp_resource_t *resource, const lc_span_t *spans,
                            size_t count, char *out, size_t capacity)
{
    lc_json_writer_t writer;

    begin_document(&writer, out, capacity, resource, "resourceSpans", "scopeSpans", "spans");
    for (size_t i = 0; i < count; ++i) {
        if (i > 0) {
            lc_json_raw(&writer, ",");
        }
        encode_span(&writer, resource, &spans[i]);
    }
    return end_document(&writer);
}

static const char *severity_text(lc_log_severity_t severity)
{
    switch (severity) {
    case LC_LOG_ERROR:
        return "ERROR";
    case LC_LOG_WARN:
        return "WARN";
    case LC_LOG_DEBUG:
        return "DEBUG";
    case LC_LOG_INFO:
    default:
        return "INFO";
    }
}

static void encode_log(lc_json_writer_t *writer, const lc_otlp_resource_t *resource,
                       const lc_log_record_t *log)
{
    lc_json_raw(writer, "{");
    time_member(writer, "timeUnixNano", true, resource, log->time_us);
    lc_json_key(writer, "severityNumber", false);
    lc_json_unsigned(writer, (uint64_t)log->severity);
    lc_json_key(writer, "severityText", false);
    lc_json_string(writer, severity_text(log->severity));
    lc_json_raw(writer, ",\"body\":{");
    lc_json_key(writer, "stringValue", true);
    lc_json_string(writer, log->body);
    lc_json_raw(writer, "}");
    if (log->has_context) {
        hex_member(writer, "traceId", false, log->context.trace_id, LC_TRACE_ID_BYTES);
        hex_member(writer, "spanId", false, log->context.span_id, LC_SPAN_ID_BYTES);
    }
    lc_json_raw(writer, "}");
}

size_t lc_otlp_encode_logs(const lc_otlp_resource_t *resource, const lc_log_record_t *logs,
                           size_t count, char *out, size_t capacity)
{
    lc_json_writer_t writer;

    begin_document(&writer, out, capacity, resource, "resourceLogs", "scopeLogs", "logRecords");
    for (size_t i = 0; i < count; ++i) {
        if (i > 0) {
            lc_json_raw(&writer, ",");
        }
        encode_log(&writer, resource, &logs[i]);
    }
    return end_document(&writer);
}

bool lc_otlp_url(const char *endpoint, const char *path, char *out, size_t capacity)
{
    size_t length = strlen(endpoint);

    while (length > 0 && endpoint[length - 1] == '/') {
        --length;
    }
    int written = snprintf(out, capacity, "%.*s%s", (int)length, endpoint, path);
    return written > 0 && (size_t)written < capacity;
}

lc_otlp_outcome_t lc_otlp_outcome(int status)
{
    if (status >= 200 && status < 300) {
        return LC_OTLP_DELIVERED;
    }
    /* The specification of OTLP/HTTP: every status but these must not be sent again. */
    switch (status) {
    case 0:
    case 408:
    case 429:
    case 502:
    case 503:
    case 504:
        return LC_OTLP_RETRY;
    default:
        return LC_OTLP_REFUSED;
    }
}

uint32_t lc_otlp_backoff_ms(unsigned failures)
{
    uint32_t pause = BACKOFF_FIRST_MS;

    for (unsigned i = 1; i < failures && pause < BACKOFF_MAX_MS; ++i) {
        pause *= 2;
    }
    return pause < BACKOFF_MAX_MS ? pause : BACKOFF_MAX_MS;
}
