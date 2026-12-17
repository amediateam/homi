const MAX_HOLD_MS = 5000;
const scrollKeys = new Set([" ", "ArrowDown", "ArrowUp", "PageDown", "PageUp", "Home", "End"]);

/** Space and the arrows also work links, buttons and the language menu: those keep their keys. */
function isControl(target: EventTarget | null): boolean {
  return target instanceof Element && target.closest("a, button, input, select, [role=menu]") !== null;
}

/** Keeps the page still while the posts fly (D30). It lets go by itself, so a lost animation never traps the page. */
export function holdScroll(): () => void {
  const stop = (event: Event) => {
    if (event instanceof KeyboardEvent && (!scrollKeys.has(event.key) || isControl(event.target))) return;
    if (event.cancelable) event.preventDefault();
  };
  const onHidden = () => {
    if (document.hidden) release();
  };
  const root = document.documentElement;
  const timer = window.setTimeout(release, MAX_HOLD_MS);

  function release() {
    window.clearTimeout(timer);
    window.removeEventListener("wheel", stop);
    window.removeEventListener("touchmove", stop);
    window.removeEventListener("keydown", stop);
    document.removeEventListener("visibilitychange", onHidden);
    root.style.removeProperty("overflow");
  }

  // A swipe that has begun, and its momentum, cannot be cancelled by an event: only this stops them.
  root.style.overflow = "hidden";

  window.addEventListener("wheel", stop, { passive: false });
  window.addEventListener("touchmove", stop, { passive: false });
  window.addEventListener("keydown", stop);
  document.addEventListener("visibilitychange", onHidden);
  return release;
}
