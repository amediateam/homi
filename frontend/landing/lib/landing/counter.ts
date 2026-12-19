import type { getLive } from "../landing-data";

export type LiveSnapshot = Awaited<ReturnType<typeof getLive>>;

export const COUNT_MS = 1200;

/** BR-LND-007: the day's number from 100 up, else the week's, else none. */
export function liveCount(live: LiveSnapshot): { count: number; period: "day" | "week" } | null {
  if (!live) return null;
  if (live.data.day >= 100) return { count: live.data.day, period: "day" };
  return live.data.week >= 100 ? { count: live.data.week, period: "week" } : null;
}

export function countAt(target: number, elapsedMs: number): number {
  const progress = Math.max(0, Math.min(1, elapsedMs / COUNT_MS));
  return Math.min(target, Math.round(target * (1 - (1 - progress) ** 3)));
}
