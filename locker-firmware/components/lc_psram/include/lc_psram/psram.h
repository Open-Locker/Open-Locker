#pragma once

#include <stdbool.h>

/*
 * Tests the PSRAM and, only when it passes, gives it to the heap: malloc() then
 * takes a block above 4 KiB from it. ESP-IDF's own test at the start stops a
 * chip with a defective PSRAM for good, and no door opens (ADR-0091).
 *
 * Call it once, first in app_main(): the test overwrites the PSRAM. False when
 * the chip has no PSRAM or a defective one; everything then uses internal RAM.
 */
bool lc_psram_start(void);
