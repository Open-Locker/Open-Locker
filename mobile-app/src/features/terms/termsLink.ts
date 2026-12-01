const ALLOWED_SCHEMES = ['https:', 'http:', 'mailto:', 'tel:'];

/** Links come from admin-written HTML inside a WebView, so only open schemes the OS hands to a browser, mail or phone app. */
export function isOpenableTermsLink(href: string): boolean {
  try {
    return ALLOWED_SCHEMES.includes(new URL(href).protocol);
  } catch {
    return false;
  }
}
