import type { OwnerListingView } from "../normalize";
import { inReview, isRefused } from "../status";

/**
 * What the done step shows (WP-81, SCR-056): a new listing (the celebration), a publish that went to the review before
 * publication (WP-94), one that review refused (WP-95), a publish the checks held for the operators («На проверке»,
 * default 26), or an edit («Сохранили», DEV-062). The mode step records it just before it opens the done step; a done
 * step loaded directly reads it from the listing. A listing in review shows the review and a refused one the refusal
 * whatever was recorded, an edit included; one whose review or refusal ended while the step is open shows the
 * celebration only when it is published.
 */
export type DoneKind = "new" | "review" | "refused" | "held" | "edit";

type Listing = Pick<OwnerListingView, "id" | "status" | "review" | "refused" | "withdrawn" | "held">;

let recorded: { id: string; kind: DoneKind } | null = null;

export function recordDone(id: string, kind: DoneKind): void {
  recorded = { id, kind };
}

/** The kind of a publish by the listing it answered; the server marks one in review or refused as held besides. */
export function publishedKind(listing: Listing | null): DoneKind {
  if (listing === null) {
    return "new";
  }
  if (inReview(listing)) {
    return "review";
  }
  return isRefused(listing) ? "refused" : listing.held ? "held" : "new";
}

/** The kind once a recorded review or refusal is over: published, held by the checks, or else what was recorded. */
function endedKind(listing: Listing, was: "review" | "refused"): DoneKind {
  if (listing.withdrawn) {
    return was;
  }
  return listing.held ? "held" : listing.status === "active" ? "new" : was;
}

export function doneKindOf(listing: Listing): DoneKind {
  if (inReview(listing)) {
    return "review";
  }
  if (isRefused(listing)) {
    return "refused";
  }
  if (recorded !== null && recorded.id === listing.id) {
    return recorded.kind === "review" || recorded.kind === "refused" ? endedKind(listing, recorded.kind) : recorded.kind;
  }
  return listing.held ? "held" : "edit";
}

/** Tests only. */
export function resetDone(): void {
  recorded = null;
}
