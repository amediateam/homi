import type { CSSProperties } from "react";

import { landingAssets } from "../../../lib/brand";
import { examplePosts } from "../../../lib/landing/examples";

/** The seven example posts around the hero (LND-005). Their places are in `app/story.css`. */
export function Posts({ label }: { label: string }) {
  return (
    <div className="story-posts" role="img" aria-label={label}>
      {examplePosts.map(({ text, photo }) => (
        <div
          key={text}
          className="post"
          data-post=""
          style={photo === undefined ? undefined : { "--photo": `url("${landingAssets.rooms[photo]}")` } as CSSProperties}
        >
          {photo !== undefined && <span className="post-photo" />}
          <span className="post-text">{text}</span>
        </div>
      ))}
    </div>
  );
}
