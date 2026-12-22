#pragma once

#include <stdbool.h>
#include <stdint.h>

#include "lc_domain/trace_context.h"

/* One line of the firmware's log, as it goes to the collector. */

#define LC_LOG_BODY_MAX 199

/* The values of the OTLP enumeration. */
typedef enum {
    LC_LOG_DEBUG = 5,
    LC_LOG_INFO = 9,
    LC_LOG_WARN = 13,
    LC_LOG_ERROR = 17,
} lc_log_severity_t;

typedef struct {
    /* Monotonic microseconds. */
    int64_t time_us;
    lc_log_severity_t severity;
    /* The span the line was written in, when there was one. */
    bool has_context;
    lc_trace_context_t context;
    /* `tag: message`, in printable ASCII. */
    char body[LC_LOG_BODY_MAX + 1];
} lc_log_record_t;

/*
 * Reads one ESP-IDF log line, `W (1234) tag: message`. A line of another form is
 * taken whole, as information. Sets severity and body; false for an empty line.
 */
bool lc_log_parse(const char *line, lc_log_record_t *out);
