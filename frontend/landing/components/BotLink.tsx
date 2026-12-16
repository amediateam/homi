"use client";

import { useEffect, useState, type ComponentPropsWithoutRef } from "react";

import { getVisitId } from "../lib/analytics/visit";
import { botStartUrl } from "../lib/links/telegram";

type BotLinkProps = Omit<ComponentPropsWithoutRef<"a">, "href"> & {
  botUsername: string;
  tag?: string;
};

export function BotLink({ botUsername, tag, ...anchor }: BotLinkProps) {
  const [visit, setVisit] = useState<string>();
  useEffect(() => {
    let mounted = true;
    queueMicrotask(() => {
      if (mounted) setVisit(getVisitId());
    });
    return () => {
      mounted = false;
    };
  }, []);

  return <a {...anchor} href={botStartUrl(botUsername, tag, visit)} />;
}
