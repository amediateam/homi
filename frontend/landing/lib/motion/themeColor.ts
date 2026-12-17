/** BR-LND-021: the browser's toolbar is dark while the dark first scene lies under it, then white. */
export function followThemeColor(story: HTMLElement, dark: string, light = "#ffffff"): () => void {
  const meta = document.querySelector<HTMLMetaElement>('meta[name="theme-color"]');
  if (!meta || typeof IntersectionObserver === "undefined") return () => {};
  // The margin leaves one line at the top of the viewport.
  const observer = new IntersectionObserver((entries) => {
    const { isIntersecting, boundingClientRect } = entries[entries.length - 1];
    // Above the scene lies the dark header.
    meta.content = isIntersecting || boundingClientRect.top > 0 ? dark : light;
  }, { rootMargin: "0px 0px -100% 0px" });
  observer.observe(story);
  return () => {
    observer.disconnect();
    meta.content = dark;
  };
}
