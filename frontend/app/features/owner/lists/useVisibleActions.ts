import { useReference } from "@/lib/reference/useReference";

import { normalizeOwnerListing, type OwnerListingView } from "../normalize";
import { actionsOf, type ActionPlace, type OwnerAction } from "../status";
import { useOwnerEnabled } from "../store";

/** Both the bar and the footer ask for actions while the listing is loading. */
const EMPTY = normalizeOwnerListing({ id: "-", status: "unknown" })!;

/** The actions drawn for a listing: `actionsOf`, without «Поддержка» while HOMI has no support bot (DEC-56). */
export function useVisibleActions(listing: OwnerListingView | null, place: ActionPlace): OwnerAction[] {
  const cabinetOn = useOwnerEnabled();
  const { supportUsername } = useReference();
  return actionsOf(listing ?? EMPTY, place, { cabinetOn }).filter((action) => action !== "support" || supportUsername !== null);
}
