"use client";

import { type ReactNode, useState } from "react";

/** A native button handles both Space and Enter. CSS moves the layers, even on a quick reversal. */
export function OwnerAgentToggle({ owner, agent, showAgentsLabel, showOwnersLabel, owners, agents }: {
  owner: string;
  agent: string;
  showAgentsLabel: string;
  showOwnersLabel: string;
  owners: ReactNode;
  agents: ReactNode;
}) {
  const [showAgents, setShowAgents] = useState(false);
  return (
    <>
      <button className="comparison-toggle" type="button" role="switch" aria-checked={showAgents}
        title={showAgents ? showOwnersLabel : showAgentsLabel}
        onClick={() => setShowAgents((shown) => !shown)}>
        <span>{owner}</span>{" "}
        <span aria-hidden="true" />
        <span>{agent}</span>
      </button>
      <div className="comparison-sets">
        <div inert={showAgents} aria-hidden={showAgents}>{owners}</div>
        <div inert={!showAgents} aria-hidden={!showAgents}>{agents}</div>
      </div>
    </>
  );
}
