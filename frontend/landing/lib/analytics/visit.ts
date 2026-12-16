const STORAGE_KEY = "homi-visit";
const ALPHABET = "abcdefghijklmnopqrstuvwxyz0123456789";
const LENGTH = 10;

export function isVisitId(value: unknown): value is string {
  return typeof value === "string" && /^[a-z0-9]{10}$/.test(value);
}

function randomVisitId(): string {
  let id = "";
  const bytes = new Uint8Array(LENGTH);
  // 252 is the largest multiple of the alphabet size below 256.
  while (id.length < LENGTH) {
    crypto.getRandomValues(bytes);
    for (const byte of bytes) {
      if (byte < 252) id += ALPHABET.charAt(byte % ALPHABET.length);
      if (id.length === LENGTH) return id;
    }
  }
  return id;
}

let blockedStorageVisit: string | undefined;

/** Call after mount. A page with blocked storage still shares one ID across its links and analytics. */
export function getVisitId(): string {
  if (blockedStorageVisit) return blockedStorageVisit;

  let newVisit: string | undefined;
  try {
    const saved = window.sessionStorage.getItem(STORAGE_KEY);
    if (isVisitId(saved)) return saved;

    newVisit = randomVisitId();
    window.sessionStorage.setItem(STORAGE_KEY, newVisit);
    return newVisit;
  } catch {
    return (blockedStorageVisit = newVisit ?? randomVisitId());
  }
}
