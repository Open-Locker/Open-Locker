#include "lc_psram/psram.h"

#include "esp_heap_caps.h"
#include "esp_log.h"
#include "esp_private/esp_psram_extram.h"
#include "esp_psram.h"
#include "sdkconfig.h"

#if CONFIG_SPIRAM_MEMTEST || CONFIG_SPIRAM_USE_MALLOC || CONFIG_SPIRAM_USE_CAPS_ALLOC
#error "ESP-IDF must not test the PSRAM or add it to the heap: lc_psram_start() does both (ADR-0091)"
#endif

/* A block up to this size stays in internal RAM. The large TLS buffers do not. */
#define INTERNAL_BLOCK_MAX 4096
/* Internal RAM that malloc() leaves for DMA buffers, as ESP-IDF reserves by default. */
#define DMA_POOL_SIZE (32 * 1024)

static const char *TAG = "lc_psram";

bool lc_psram_start(void)
{
    if (!esp_psram_is_initialized()) {
        ESP_LOGW(TAG, "no PSRAM found: everything uses internal RAM");
        return false;
    }
    if (!esp_psram_extram_test()) {
        ESP_LOGE(TAG, "the PSRAM is defective and not used: replace the board");
        return false;
    }
    if (esp_psram_extram_add_to_heap_allocator() != ESP_OK) {
        ESP_LOGE(TAG, "the PSRAM could not be added to the heap");
        return false;
    }
    heap_caps_malloc_extmem_enable(INTERNAL_BLOCK_MAX);
    if (esp_psram_extram_reserve_dma_pool(DMA_POOL_SIZE) != ESP_OK) {
        ESP_LOGW(TAG, "no internal RAM could be reserved for DMA");
    }
    return true;
}
