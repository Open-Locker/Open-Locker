#include "lc_crash_report/crash_report.h"

#include <inttypes.h>
#include <stdbool.h>
#include <stdio.h>

#include "esp_log.h"
#include "esp_system.h"
#include "sdkconfig.h"

#if CONFIG_ESP_COREDUMP_ENABLE_TO_FLASH
#include "esp_core_dump.h"

/* Each call is written as "0x12345678 ". */
#define CALL_TEXT_LENGTH 11
#define CALLS_MAX (sizeof(((esp_core_dump_summary_t *)0)->exc_bt_info.bt) / sizeof(uint32_t))
#endif

static const char *TAG = "lc_crash_report";

/* NULL for a start that somebody asked for: power on, reset, a restart by the firmware. */
static const char *fault_name(esp_reset_reason_t reason)
{
    switch (reason) {
    case ESP_RST_PANIC:
        return "a crash";
    case ESP_RST_INT_WDT:
        return "the interrupt watchdog";
    case ESP_RST_TASK_WDT:
        return "the task watchdog";
    case ESP_RST_WDT:
        return "a watchdog";
    case ESP_RST_BROWNOUT:
        return "a supply voltage that was too low";
    default:
        return NULL;
    }
}

#if CONFIG_ESP_COREDUMP_ENABLE_TO_FLASH
/* The full report stays in the partition until the next crash. */
static void log_core_dump(void)
{
    static esp_core_dump_summary_t summary;
    char reason[192];

    if (esp_core_dump_get_summary(&summary) != ESP_OK) {
        ESP_LOGW(TAG, "no crash report was stored");
        return;
    }
    if (esp_core_dump_get_panic_reason(reason, sizeof(reason)) == ESP_OK) {
        /* The watchdog names the blocked task on a second line; one log line keeps both. */
        for (char *c = reason; *c != '\0'; ++c) {
            if (*c == '\n' || *c == '\r') {
                *c = ' ';
            }
        }
        ESP_LOGE(TAG, "reason: %s", reason);
    }
    ESP_LOGE(TAG, "task %s at 0x%08" PRIx32 ", firmware %.9s", summary.exc_task, summary.exc_pc,
             (const char *)summary.app_elf_sha256);

    char calls[CALLS_MAX * CALL_TEXT_LENGTH + 1] = "";
    size_t length = 0;
    for (uint32_t i = 0; i < summary.exc_bt_info.depth && i < CALLS_MAX; ++i) {
        length += (size_t)snprintf(calls + length, sizeof(calls) - length, "0x%08" PRIx32 " ",
                                   summary.exc_bt_info.bt[i]);
    }
    ESP_LOGE(TAG, "calls: %s", calls);
}
#endif

void lc_crash_report_log(void)
{
    const esp_reset_reason_t reason = esp_reset_reason();
    const char *fault = fault_name(reason);

    if (fault == NULL) {
        return;
    }
    ESP_LOGE(TAG, "the last run was ended by %s", fault);
#if CONFIG_ESP_COREDUMP_ENABLE_TO_FLASH
    /*
     * The others end the run without a new core dump. A watchdog that resets the
     * chip in hardware writes none either, so the stored one can still be older.
     */
    if (reason == ESP_RST_PANIC || reason == ESP_RST_INT_WDT || reason == ESP_RST_TASK_WDT) {
        log_core_dump();
    }
#endif
}
