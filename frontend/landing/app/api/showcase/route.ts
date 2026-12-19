import type { NextRequest } from "next/server";

import { getLandingBrand } from "@/lib/brand";
import { searchRedirect } from "@/lib/landing/showcase";

/** A search without JavaScript still opens the same Mini App feed (DEC-95). */
export function GET(request: NextRequest) {
  const location = searchRedirect(getLandingBrand().botUsername, request.nextUrl.searchParams);
  return new Response(null, { status: 303, headers: { Location: location, "Cache-Control": "no-store" } });
}
