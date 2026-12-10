import type { LiveFlow } from "@/features/filters/flow";

/**
 * The noisy radar (WP-65, BR-APP-129, DEC-130): a radar that would send this many listings a day or more is not
 * created at once — the new-radar sheet first offers the step «Уточним радар». A constant of the Mini App, as legacy's
 * `NOISY_RADAR_PER_DAY` of `followNudge.js`; the API serves no threshold.
 */
export const NOISY_RADAR_PER_DAY = 15;

/**
 * Whether the forecast of `GET /listings/flow` is noisy: `week / days` at 15 a day or more. No flow — a failed or
 * malformed read, `days: 0`, which `normalizeFlow` already turns into `null` — is not noisy (legacy `.catch(() =>
 * null)`), so a failure never holds a radar back.
 */
export function isNoisyFlow(flow: LiveFlow | null): boolean {
  return flow !== null && flow.days > 0 && flow.week / flow.days >= NOISY_RADAR_PER_DAY;
}
