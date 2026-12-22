#include "lc_trace/log_record.h"

#include <string.h>

static lc_log_severity_t severity_of(char letter)
{
    switch (letter) {
    case 'E':
        return LC_LOG_ERROR;
    case 'W':
        return LC_LOG_WARN;
    case 'D':
    case 'V':
        return LC_LOG_DEBUG;
    default:
        return LC_LOG_INFO;
    }
}

/* The text after `X (<time>) `, or NULL when the line does not start like that. */
static const char *after_prefix(const char *line)
{
    if (line[0] == '\0' || strchr("EWIDV", line[0]) == NULL || strncmp(line + 1, " (", 2) != 0) {
        return NULL;
    }
    const char *end = strstr(line + 3, ") ");
    return end == NULL ? NULL : end + 2;
}

bool lc_log_parse(const char *line, lc_log_record_t *out)
{
    const char *body = after_prefix(line);
    size_t length = 0;

    out->severity = body == NULL ? LC_LOG_INFO : severity_of(line[0]);
    for (const char *c = body == NULL ? line : body; *c != '\0' && length < LC_LOG_BODY_MAX; ++c) {
        if (*c == '\r' || *c == '\n') {
            break;
        }
        /* JSON needs valid UTF-8, and a cut line may end inside a character. */
        out->body[length++] = *c >= 0x20 && *c <= 0x7E ? *c : '?';
    }
    out->body[length] = '\0';
    return length > 0;
}
