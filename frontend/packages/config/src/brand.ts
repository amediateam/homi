export interface BrandProfile {
  readonly name: string;
  readonly url: string;
}

/** Public product constants shared by the landing and the Mini App. */
export const brand = {
  name: "HOMI",
  siteUrl: "https://homi.uz",
  instagramUrl: null as string | null,
  profiles: [] as readonly BrandProfile[],
} as const;
