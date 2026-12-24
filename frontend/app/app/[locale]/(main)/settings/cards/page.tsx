import { Suspense } from "react";

import { CardStyleRoute } from "@/features/settings/CardStyleRoute";

/** Settings › Card style «Вид карточек» (SCR-048), WP-31: the page over the settings screen, which the layout keeps mounted. */
export default function Page() {
  return (
    <Suspense fallback={null}>
      <CardStyleRoute />
    </Suspense>
  );
}
