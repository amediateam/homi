/**
 * What lies below a full-screen layer is `inert` while the layer covers it (KI-41): out of the Tab order, of the
 * accessibility tree and of the taps. The layers of the shell — `RouteOverlay`, `SubPage` — register their root here
 * (`useCoveringLayer`); the one shown on top decides, and everything beside its path up to the shell's root
 * (`[data-shell]`) is marked. So the layer's own subtree stays usable (its child routes, an in-place standalone sheet),
 * and so does everything outside the shell: the sheets and dialogs portalled to `<body>`, the app's toast. A layer that
 * is itself portalled to `<body>` — the photo viewer, the owner's place picker — covers the shell as a whole and marks
 * nothing beside it. Over the picker the sheets and the toast stay in sight and usable; the viewer and the fullscreen
 * map are painted above the toast on purpose (`--z-viewer`, `03` §3.6). Without a shell in the document (the
 * development gallery) a layer marks nothing.
 *
 * Every change unmarks at once and marks again in a microtask, after the commit and before the paint: a layer that
 * opens still finds the element that had the focus, and one that closes can give the focus back to an element that
 * was inert a moment ago (`useLayerFocus`), whatever order React runs the effects of nested layers in.
 */

const SHELL = "[data-shell]";

/** The layer is portalled out of the shell it covers. */
export function outsideShell(layer: HTMLElement): boolean {
  return layer.closest(SHELL) === null;
}

/** The roots of the layers shown now; a hidden (`<Activity>`) or unmounted layer has left. */
const layers = new Set<HTMLElement>();
/** The elements marked here: an `inert` of another owner is never taken away. */
const marked = new Set<HTMLElement>();
let observer: MutationObserver | null = null;
let scheduled = false;

function zIndexOf(element: HTMLElement): number {
  const level = Number.parseInt(getComputedStyle(element).zIndex, 10);
  return Number.isNaN(level) ? 0 : level;
}

/** The outermost layer around `layer`: it holds the stacking context the layer is painted in. */
function outermost(layer: HTMLElement): HTMLElement {
  let outer = layer;
  for (const other of layers) {
    if (other !== outer && other.contains(outer)) {
      outer = other;
    }
  }
  return outer;
}

/** `a` is painted above `b`: a layer inside another one is, else the higher z-index, else the later in the document. */
function isAbove(a: HTMLElement, b: HTMLElement): boolean {
  if (a.contains(b)) {
    return false;
  }
  if (b.contains(a)) {
    return true;
  }
  const outerA = outermost(a);
  const outerB = outermost(b);
  const [first, second] = outerA === outerB ? [a, b] : [outerA, outerB];
  const difference = zIndexOf(first) - zIndexOf(second);
  if (difference !== 0) {
    return difference > 0;
  }
  return (second.compareDocumentPosition(first) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
}

function topLayer(): HTMLElement | null {
  let top: HTMLElement | null = null;
  for (const layer of layers) {
    if (layer.isConnected && (top === null || isAbove(layer, top))) {
      top = layer;
    }
  }
  return top;
}

function unmark(): void {
  observer?.disconnect();
  for (const element of marked) {
    element.removeAttribute("inert");
  }
  marked.clear();
}

function markElement(element: Element): void {
  if (element instanceof HTMLElement && !element.hasAttribute("inert")) {
    element.setAttribute("inert", "");
    marked.add(element);
  }
}

function mark(): void {
  scheduled = false;
  unmark();
  const top = topLayer();
  if (top === null) {
    return;
  }
  const shell = top.closest<HTMLElement>(SHELL);
  if (shell === null) {
    document.querySelectorAll(SHELL).forEach(markElement);
    return;
  }
  // A page part that streams in later, or a nudge that shows under the layer, is marked too.
  observer ??= new MutationObserver(mark);
  for (let node = top; node !== shell && node.parentElement !== null; node = node.parentElement) {
    observer.observe(node.parentElement, { childList: true });
    for (const sibling of node.parentElement.children) {
      if (sibling !== node) {
        markElement(sibling);
      }
    }
  }
}

/** Everything is usable until the end of this commit; then the layers still shown mark what lies below them. */
export function uncover(): void {
  unmark();
  if (!scheduled) {
    scheduled = true;
    queueMicrotask(mark);
  }
}

/** Registers a shown layer; the returned function takes it away. */
export function coverBelow(layer: HTMLElement): () => void {
  layers.add(layer);
  uncover();
  return () => {
    layers.delete(layer);
    uncover();
  };
}
