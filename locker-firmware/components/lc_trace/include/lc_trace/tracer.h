#pragma once

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "lc_domain/command.h"
#include "lc_domain/trace_context.h"
#include "lc_trace/ring.h"

/*
 * Records spans: what the device did, when, and as part of which trace. One
 * task (the owner task) begins and ends spans; finished ones go to a ring that
 * another task empties. Recording cannot fail and never waits, so it cannot
 * hold up or change an unlock.
 */

#define LC_SPAN_NAME_MAX 95
#define LC_SPAN_ATTRIBUTES_MAX 10
/* All text values of one span, with a terminator each. */
#define LC_SPAN_TEXT_MAX 400

/* The values of the OTLP enumeration. */
typedef enum {
    LC_SPAN_INTERNAL = 1,
    LC_SPAN_PRODUCER = 4,
    LC_SPAN_CONSUMER = 5,
} lc_span_kind_t;

typedef struct {
    /* A string constant. */
    const char *key;
    bool is_text;
    int64_t number;
    /* Where the value starts in `text` of the span. */
    uint16_t text_at;
} lc_span_attribute_t;

typedef struct {
    lc_trace_context_t context;
    bool has_parent;
    uint8_t parent_id[LC_SPAN_ID_BYTES];
    lc_span_kind_t kind;
    bool failed;
    /* Monotonic microseconds; the export turns them into wall-clock time. */
    int64_t start_us;
    int64_t end_us;
    char name[LC_SPAN_NAME_MAX + 1];
    lc_span_attribute_t attributes[LC_SPAN_ATTRIBUTES_MAX];
    size_t attribute_count;
    char text[LC_SPAN_TEXT_MAX];
    size_t text_length;
} lc_span_t;

/* Spans that can be open inside each other. */
#define LC_TRACER_DEPTH 4
/* Published messages that can wait for the broker's acknowledgement. */
#define LC_TRACER_PUBLISHES 16
/* Transactions whose later messages still join their trace. */
#define LC_TRACER_TRANSACTIONS 32

typedef struct {
    void *ctx;
    int64_t (*now_us)(void *ctx);
    void (*random)(void *ctx, void *out, size_t length);
    /* Around each use of the ring, which another task empties. */
    void (*lock)(void *ctx);
    void (*unlock)(void *ctx);
} lc_tracer_source_t;

/*
 * The bulk of a tracer. It may be in PSRAM, because no traced call follows a
 * pointer in it; only the export follows the keys of the spans. Fields are private.
 */
typedef struct {
    lc_span_t open[LC_TRACER_DEPTH];
    struct {
        uint32_t publish_id;
        /* 0 when the entry is free; otherwise the order of arrival. */
        uint32_t order;
        lc_span_t span;
    } publishes[LC_TRACER_PUBLISHES];
    struct {
        char id[LC_ID_MAX + 1];
        lc_trace_context_t context;
    } transactions[LC_TRACER_TRANSACTIONS];
} lc_tracer_memory_t;

/*
 * Caller-allocated, in internal RAM: an unlock follows these pointers, and no
 * unlock depends on PSRAM (ADR-0091). Fields are private.
 */
typedef struct {
    lc_tracer_source_t source;
    lc_ring_t *finished;
    lc_tracer_memory_t *memory;
    /* May pass LC_TRACER_DEPTH: deeper spans are counted and not recorded. */
    size_t depth;
    uint32_t publish_order;
    size_t next_transaction;
} lc_tracer_t;

/* `finished` holds lc_span_t slots. */
void lc_tracer_init(lc_tracer_t *tracer, lc_tracer_memory_t *memory, lc_ring_t *finished,
                    const lc_tracer_source_t *source);

/*
 * Opens a span. Its parent is `parent`, or the innermost open span when that is
 * NULL; with neither, a new trace starts. `start_us` 0 means now. Every begin
 * needs one end. The result is NULL when too many spans are open; the
 * attribute functions accept that.
 */
lc_span_t *lc_tracer_begin(lc_tracer_t *tracer, const char *name, lc_span_kind_t kind,
                           const lc_trace_context_t *parent, int64_t start_us);
/* Closes the innermost open span. */
void lc_tracer_end(lc_tracer_t *tracer);

/* Closes the innermost open span once the broker's answer to `publish_id` is known. */
void lc_tracer_end_on_publish(lc_tracer_t *tracer, uint32_t publish_id);
void lc_tracer_publish_result(lc_tracer_t *tracer, uint32_t publish_id, bool acknowledged);

/* The innermost open span, or NULL. */
lc_span_t *lc_tracer_current(lc_tracer_t *tracer);
/* The outermost open span, or NULL. */
lc_span_t *lc_tracer_root(lc_tracer_t *tracer);

/* Links a transaction to the innermost open span, for the messages that follow later. */
void lc_tracer_remember(lc_tracer_t *tracer, const char *transaction_id);
/* NULL when the transaction is not known (any more). */
const lc_trace_context_t *lc_tracer_recall(const lc_tracer_t *tracer, const char *transaction_id);

/* A value that does not fit, or one attribute too many, is left out. `span` may be NULL. */
void lc_span_text(lc_span_t *span, const char *key, const char *value);
void lc_span_number(lc_span_t *span, const char *key, int64_t value);
void lc_span_fail(lc_span_t *span);
