import type { OwnerListingView } from "../normalize";
import { inReview } from "../status";

/**
 * What the done step shows (WP-81, SCR-056): a new listing (the celebration), a publish that went to the review before
 * publication (WP-94), a publish the checks held for the operators («На проверке», default 26), or an edit
 * («Сохранили», DEV-062). The mode step records it just before it opens the done step; a done step loaded directly
 * reads it from the listing. A listing in review shows the review whatever was recorded, an edit included; one whose
 * review ended while the step is open shows the celebration only when it is published, and never after a refusal.
 */
export type DoneKind = "new" | "review" | "held" | "edit";

type Listing = Pick<OwnerListingView, "id" | "status" | "review" | "withdrawn" | "held">;

let recorded: { id: string; kind: DoneKind } | null = null;

export function recordDone(id: string, kind: DoneKind): void {
  recorded = { id, kind };
}

/** The kind of a publish by the listing it answered; the server marks one in review as held besides. */
export function publishedKind(listing: Listing | null): DoneKind {
  if (listing === null) {
    return "new";
  }
  return inReview(listing) ? "review" : listing.held ? "held" : "new";
}

/** The kind once a recorded review is over: published, held by the checks, or anything else, which stays the review. */
function endedReviewKind(listing: Listing): DoneKind {
  if (listing.withdrawn) {
    return "review";
  }
  return listing.held ? "held" : listing.status === "active" ? "new" : "review";
}

export function doneKindOf(listing: Listing): DoneKind {
  if (inReview(listing)) {
    return "review";
  }
  if (recorded !== null && recorded.id === listing.id) {
    return recorded.kind === "review" ? endedReviewKind(listing) : recorded.kind;
  }
  return listing.held ? "held" : "edit";
}

/** Tests only. */
export function resetDone(): void {
  recorded = null;
}
