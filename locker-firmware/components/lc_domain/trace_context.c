#include "lc_domain/trace_context.h"

#include <string.h>

/* `00-` + 32 + `-` + 16 + `-` + 2 */
#define TEXT_LENGTH (LC_TRACEPARENT_SIZE - 1)
#define TRACE_ID_AT 3
#define SPAN_ID_AT 36
#define FLAGS_AT 53
#define FLAG_SAMPLED 0x01

static int hex_value(char c)
{
    if (c >= '0' && c <= '9') {
        return c - '0';
    }
    /* The specification allows lower case only. */
    return c >= 'a' && c <= 'f' ? c - 'a' + 10 : -1;
}

/* False on a character that is not hex. `any` tells whether a bit is set. */
static bool read_hex(const char *text, uint8_t *out, size_t length, bool *any)
{
    *any = false;
    for (size_t i = 0; i < length; ++i) {
        int high = hex_value(text[2 * i]);
        int low = hex_value(text[2 * i + 1]);
        if (high < 0 || low < 0) {
            return false;
        }
        out[i] = (uint8_t)(high << 4 | low);
        *any = *any || out[i] != 0;
    }
    return true;
}

bool lc_traceparent_parse(const char *text, lc_trace_context_t *out)
{
    lc_trace_context_t context;
    uint8_t flags;
    bool trace_set;
    bool span_set;
    bool flags_set;

    memset(out, 0, sizeof(*out));
    if (strlen(text) != TEXT_LENGTH || strncmp(text, "00-", 3) != 0 ||
        text[SPAN_ID_AT - 1] != '-' || text[FLAGS_AT - 1] != '-' ||
        !read_hex(text + TRACE_ID_AT, context.trace_id, LC_TRACE_ID_BYTES, &trace_set) ||
        !read_hex(text + SPAN_ID_AT, context.span_id, LC_SPAN_ID_BYTES, &span_set) ||
        !read_hex(text + FLAGS_AT, &flags, 1, &flags_set) || !trace_set || !span_set) {
        return false;
    }
    context.sampled = (flags & FLAG_SAMPLED) != 0;
    *out = context;
    return true;
}

void lc_trace_hex(const uint8_t *bytes, size_t length, char *out)
{
    static const char DIGITS[] = "0123456789abcdef";

    for (size_t i = 0; i < length; ++i) {
        out[2 * i] = DIGITS[bytes[i] >> 4];
        out[2 * i + 1] = DIGITS[bytes[i] & 0x0F];
    }
    out[2 * length] = '\0';
}

void lc_traceparent_format(const lc_trace_context_t *context, char out[LC_TRACEPARENT_SIZE])
{
    memcpy(out, "00-", 3);
    lc_trace_hex(context->trace_id, LC_TRACE_ID_BYTES, out + TRACE_ID_AT);
    out[SPAN_ID_AT - 1] = '-';
    lc_trace_hex(context->span_id, LC_SPAN_ID_BYTES, out + SPAN_ID_AT);
    memcpy(out + FLAGS_AT - 1, context->sampled ? "-01" : "-00", 4);
}
