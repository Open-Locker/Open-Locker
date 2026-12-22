#include "lc_trace/ring.h"

#include <string.h>

static uint8_t *slot(const lc_ring_t *ring, size_t index)
{
    return ring->slots + (ring->head + index) % ring->capacity * ring->slot_size;
}

void lc_ring_init(lc_ring_t *ring, void *memory, size_t slot_size, size_t capacity)
{
    *ring = (lc_ring_t){.slots = memory, .slot_size = slot_size, .capacity = capacity};
}

void lc_ring_push(lc_ring_t *ring, const void *item)
{
    if (ring->count == ring->capacity) {
        ring->head = (ring->head + 1) % ring->capacity;
        --ring->count;
        ++ring->dropped;
    }
    memcpy(slot(ring, ring->count), item, ring->slot_size);
    ++ring->count;
}

static size_t copy(const lc_ring_t *ring, size_t from, void *out, size_t n)
{
    for (size_t i = 0; i < n; ++i) {
        memcpy((uint8_t *)out + i * ring->slot_size, slot(ring, from + i), ring->slot_size);
    }
    return n;
}

size_t lc_ring_take(lc_ring_t *ring, void *out, size_t max)
{
    size_t n = copy(ring, 0, out, ring->count < max ? ring->count : max);
    ring->head = (ring->head + n) % ring->capacity;
    ring->count -= n;
    return n;
}

size_t lc_ring_newest(const lc_ring_t *ring, void *out, size_t max)
{
    size_t n = ring->count < max ? ring->count : max;
    return copy(ring, ring->count - n, out, n);
}
