#pragma once

#include <stddef.h>

/*
 * Posts OTLP documents over HTTPS. The certificate of the collector is always
 * checked; plain http:// works on development builds only. One task uses it,
 * and a call blocks that task for up to a network timeout.
 */

typedef struct {
    const char *url;
    /* `Name=value`, or an empty string for no extra header. Never logged. */
    const char *header;
    const char *body;
    size_t length;
} lc_otlp_post_t;

/* The HTTP status, or 0 when there was no answer. The connection stays open. */
int lc_otlp_http_post(const lc_otlp_post_t *post);

/* Closes the connection, if any. */
void lc_otlp_http_close(void);
