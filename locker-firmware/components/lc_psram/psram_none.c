#include "lc_psram/psram.h"

/* For a chip that is built without PSRAM support. */
bool lc_psram_start(void)
{
    return false;
}
