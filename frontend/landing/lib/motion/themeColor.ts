/**
 * BR-LND-021: the browser's toolbar is dark until the dark first scene has gone under it, then white. `end` is the
 * scene's last pixel. The observed area is everything above the viewport's top, so a jump over the scene counts too.
 */
export function followThemeColor(end: Element, dark: string, light = "#ffffff"): () => void {
  const meta = document.querySelector<HTMLMetaElement>('meta[name="theme-color"]');
  if (!meta || typeof IntersectionObserver === "undefined") return () => {};
  const observer = new IntersectionObserver((entries) => {
    meta.content = entries[entries.length - 1].isIntersecting ? light : dark;
  }, { rootMargin: "1000000px 0px -100% 0px" });
  observer.observe(end);
  return () => {
    observer.disconnect();
    meta.content = dark;
  };
}
