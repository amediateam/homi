export const devFlags = {
  /** DEV-039: omit fallback numbers when the landing API is unavailable. */
  dev039NoPlaceholderNumbers: false,
  /** DEV-040: attribute QR bot starts to the landing QR. */
  dev040AttributedQr: false,
  /** DEV-042: serve a manifest in the page's locale. */
  dev042LocaleManifest: false,
} as const;
