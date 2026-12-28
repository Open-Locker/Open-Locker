#pragma once

#include <stddef.h>
#include <stdint.h>

/*
 * A ring of equal slots in memory the caller provides. When it is full the
 * oldest slot is overwritten and counted: new spans and logs matter most, and
 * recording never waits. Not locked; the caller does that.
 */

typedef struct {
    uint8_t *slots;
    size_t slot_size;
    size_t capacity;
    size_t head;
    size_t count;
    uint32_t dropped;
} lc_ring_t;

/* `capacity` slots of `slot_size` bytes in `memory`. */
void lc_ring_init(lc_ring_t *ring, void *memory, size_t slot_size, size_t capacity);
void lc_ring_push(lc_ring_t *ring, const void *item);
/* Moves up to `max` of the oldest items to `out`, oldest first. Returns how many. */
size_t lc_ring_take(lc_ring_t *ring, void *out, size_t max);
/* Copies up to `max` of the newest items to `out`, oldest first, and keeps them. */
size_t lc_ring_newest(const lc_ring_t *ring, void *out, size_t max);
