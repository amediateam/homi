"use client";

import { useEffect, useState, type ComponentPropsWithoutRef } from "react";

import { getVisitId } from "../lib/analytics/visit";
import { botStartUrl, readSourceTag } from "../lib/links/telegram";

type BotLinkProps = Omit<ComponentPropsWithoutRef<"a">, "href"> & {
  botUsername: string;
  tag?: string;
  tagFromLocation?: boolean;
};

export function BotLink({ botUsername, tag, tagFromLocation = false, ...anchor }: BotLinkProps) {
  const [attribution, setAttribution] = useState<{ visit: string; tag?: string }>();
  useEffect(() => {
    let mounted = true;
    queueMicrotask(() => {
      if (mounted) {
        setAttribution({
          visit: getVisitId(),
          tag: tagFromLocation ? readSourceTag(new URLSearchParams(window.location.search)) : tag,
        });
      }
    });
    return () => {
      mounted = false;
    };
  }, [tag, tagFromLocation]);

  return <a {...anchor} href={botStartUrl(botUsername, attribution?.tag ?? tag, attribution?.visit)} />;
}
