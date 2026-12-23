#pragma once

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

/* The position of a span in a trace, and its W3C text form (ADR-0042). */

/* A W3C traceparent, `00-<32 hex>-<16 hex>-<2 hex>`, with its terminator. */
#define LC_TRACEPARENT_SIZE 56
#define LC_TRACE_ID_BYTES 16
#define LC_SPAN_ID_BYTES 8

typedef struct {
    uint8_t trace_id[LC_TRACE_ID_BYTES];
    uint8_t span_id[LC_SPAN_ID_BYTES];
    /* False: the caller asked not to record; the context is still passed on. */
    bool sampled;
} lc_trace_context_t;

/* False for anything that is not a valid version 00 traceparent with non-zero ids. */
bool lc_traceparent_parse(const char *text, lc_trace_context_t *out);
void lc_traceparent_format(const lc_trace_context_t *context, char out[LC_TRACEPARENT_SIZE]);

/* Lower-case hex with a terminator; `out` holds 2 * length + 1 characters. */
void lc_trace_hex(const uint8_t *bytes, size_t length, char *out);
