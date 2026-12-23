#pragma once

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "lc_trace/log_record.h"
#include "lc_trace/tracer.h"

/* The OTLP/HTTP JSON format and the rules for sending it. Pure: no I/O. */

typedef struct {
    const char *service_name;
    const char *service_version;
    /* The locker UUID. May be empty. */
    const char *instance_id;
    /* Added to a monotonic time to get microseconds since 1970. */
    int64_t unix_offset_us;
} lc_otlp_resource_t;

/* Each writes one JSON document and returns its length, or 0 when it does not fit. */
size_t lc_otlp_encode_spans(const lc_otlp_resource_t *resource, const lc_span_t *spans,
                            size_t count, char *out, size_t capacity);
size_t lc_otlp_encode_logs(const lc_otlp_resource_t *resource, const lc_log_record_t *logs,
                           size_t count, char *out, size_t capacity);

/* `<endpoint><path>`, with one slash between them. False when it does not fit. */
bool lc_otlp_url(const char *endpoint, const char *path, char *out, size_t capacity);

typedef enum {
    LC_OTLP_DELIVERED = 0,
    /* Sending the same bytes again cannot help. */
    LC_OTLP_REFUSED,
    LC_OTLP_RETRY,
} lc_otlp_outcome_t;

/* `status` is the HTTP status, or 0 when there was no answer. */
lc_otlp_outcome_t lc_otlp_outcome(int status);

/* The pause before the next try after `failures` tries in a row failed. */
uint32_t lc_otlp_backoff_ms(unsigned failures);
