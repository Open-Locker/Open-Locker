#include "lc_trace/tracer.h"

#include <string.h>

#include "lc_domain/text.h"

void lc_tracer_init(lc_tracer_t *tracer, lc_tracer_memory_t *memory, lc_ring_t *finished,
                    const lc_tracer_source_t *source)
{
    memset(tracer, 0, sizeof(*tracer));
    memset(memory, 0, sizeof(*memory));
    tracer->memory = memory;
    tracer->source = *source;
    tracer->finished = finished;
}

static int64_t now(const lc_tracer_t *tracer)
{
    return tracer->source.now_us(tracer->source.ctx);
}

/* An all-zero id means "none", so it is never handed out. */
static void random_id(const lc_tracer_t *tracer, uint8_t *id, size_t length)
{
    tracer->source.random(tracer->source.ctx, id, length);
    id[length - 1] |= 1;
}

lc_span_t *lc_tracer_current(lc_tracer_t *tracer)
{
    return tracer->depth == 0 || tracer->depth > LC_TRACER_DEPTH
               ? NULL
               : &tracer->memory->open[tracer->depth - 1];
}

lc_span_t *lc_tracer_root(lc_tracer_t *tracer)
{
    return tracer->depth == 0 ? NULL : &tracer->memory->open[0];
}

lc_span_t *lc_tracer_begin(lc_tracer_t *tracer, const char *name, lc_span_kind_t kind,
                           const lc_trace_context_t *parent, int64_t start_us)
{
    if (parent == NULL && lc_tracer_current(tracer) != NULL) {
        parent = &lc_tracer_current(tracer)->context;
    }
    if (++tracer->depth > LC_TRACER_DEPTH) {
        return NULL;
    }

    lc_span_t *span = &tracer->memory->open[tracer->depth - 1];
    memset(span, 0, sizeof(*span));
    if (parent != NULL) {
        span->context = *parent;
        span->has_parent = true;
        memcpy(span->parent_id, parent->span_id, sizeof(span->parent_id));
    } else {
        random_id(tracer, span->context.trace_id, sizeof(span->context.trace_id));
        span->context.sampled = true;
    }
    random_id(tracer, span->context.span_id, sizeof(span->context.span_id));
    span->kind = kind;
    span->start_us = start_us != 0 ? start_us : now(tracer);
    (void)lc_text_copy(span->name, sizeof(span->name), name);
    return span;
}

static void finish(lc_tracer_t *tracer, lc_span_t *span)
{
    span->end_us = now(tracer);
    if (!span->context.sampled) {
        return;
    }
    tracer->source.lock(tracer->source.ctx);
    lc_ring_push(tracer->finished, span);
    tracer->source.unlock(tracer->source.ctx);
}

void lc_tracer_end(lc_tracer_t *tracer)
{
    lc_span_t *span = lc_tracer_current(tracer);
    if (span != NULL) {
        finish(tracer, span);
    }
    if (tracer->depth > 0) {
        --tracer->depth;
    }
}

void lc_tracer_end_on_publish(lc_tracer_t *tracer, uint32_t publish_id)
{
    const lc_span_t *span = lc_tracer_current(tracer);
    if (span != NULL) {
        size_t slot = 0;
        /* A free entry has order 0, so it is found before the oldest one in use. */
        for (size_t i = 1; i < LC_TRACER_PUBLISHES; ++i) {
            if (tracer->memory->publishes[i].order < tracer->memory->publishes[slot].order) {
                slot = i;
            }
        }
        if (tracer->memory->publishes[slot].order != 0) {
            lc_span_fail(&tracer->memory->publishes[slot].span);
            finish(tracer, &tracer->memory->publishes[slot].span);
        }
        tracer->memory->publishes[slot].publish_id = publish_id;
        tracer->memory->publishes[slot].order = ++tracer->publish_order;
        tracer->memory->publishes[slot].span = *span;
    }
    if (tracer->depth > 0) {
        --tracer->depth;
    }
}

void lc_tracer_publish_result(lc_tracer_t *tracer, uint32_t publish_id, bool acknowledged)
{
    for (size_t i = 0; i < LC_TRACER_PUBLISHES; ++i) {
        if (tracer->memory->publishes[i].order != 0 && tracer->memory->publishes[i].publish_id == publish_id) {
            if (!acknowledged) {
                lc_span_fail(&tracer->memory->publishes[i].span);
            }
            finish(tracer, &tracer->memory->publishes[i].span);
            tracer->memory->publishes[i].order = 0;
            return;
        }
    }
}

void lc_tracer_remember(lc_tracer_t *tracer, const char *transaction_id)
{
    const lc_span_t *span = lc_tracer_current(tracer);
    if (span == NULL || transaction_id[0] == '\0') {
        return;
    }
    size_t slot = tracer->next_transaction;
    if (lc_text_copy(tracer->memory->transactions[slot].id, sizeof(tracer->memory->transactions[slot].id),
                     transaction_id)) {
        tracer->memory->transactions[slot].context = span->context;
        tracer->next_transaction = (slot + 1) % LC_TRACER_TRANSACTIONS;
    }
}

const lc_trace_context_t *lc_tracer_recall(const lc_tracer_t *tracer, const char *transaction_id)
{
    if (transaction_id[0] == '\0') {
        return NULL;
    }
    /* Newest first: a repeated command continues the trace of its last delivery. */
    for (size_t back = 1; back <= LC_TRACER_TRANSACTIONS; ++back) {
        size_t slot = (tracer->next_transaction + LC_TRACER_TRANSACTIONS - back) %
                      LC_TRACER_TRANSACTIONS;
        if (strncmp(tracer->memory->transactions[slot].id, transaction_id, LC_ID_MAX + 1) == 0) {
            return &tracer->memory->transactions[slot].context;
        }
    }
    return NULL;
}

/* ---- Attributes ---- */

static bool has_room(const lc_span_t *span)
{
    return span != NULL && span->attribute_count < LC_SPAN_ATTRIBUTES_MAX;
}

void lc_span_text(lc_span_t *span, const char *key, const char *value)
{
    if (!has_room(span) || span->text_length >= sizeof(span->text) ||
        !lc_text_copy(span->text + span->text_length, sizeof(span->text) - span->text_length,
                      value)) {
        return;
    }
    span->attributes[span->attribute_count++] = (lc_span_attribute_t){
        .key = key, .is_text = true, .text_at = (uint16_t)span->text_length};
    span->text_length += strlen(value) + 1;
}

void lc_span_number(lc_span_t *span, const char *key, int64_t value)
{
    if (!has_room(span)) {
        return;
    }
    span->attributes[span->attribute_count++] = (lc_span_attribute_t){.key = key, .number = value};
}

void lc_span_fail(lc_span_t *span)
{
    if (span != NULL) {
        span->failed = true;
    }
}
