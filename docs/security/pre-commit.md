# Secret scan before a commit

CI scans every commit of a pull request (`.github/workflows/tooling.yml`). A secret found there is already in the history and has to be rotated. The same script can stop it before the commit.

Install it once per clone; it then runs in every linked worktree too, because git keeps the hooks in the common directory:

```bash
hook="$(git rev-parse --git-common-dir)/hooks/pre-commit"
test -e "$hook" && echo "a pre-commit hook exists already: add the line below to it" || {
    printf '#!/bin/sh\nexec "$(git rev-parse --show-toplevel)/scripts/security/scan-secrets.sh" tree\n' > "$hook"
    chmod +x "$hook"
}
```

- `tree` reads every tracked or staged file as it is in the working tree. It prints the file, the line and the name of the pattern, never the value.
- A synthetic value in a test: build it at run time, or add a reviewed row to `scripts/security/secret-allowlist.txt`.
- The hook is a convenience of the developer's machine and can be skipped with `--no-verify`. The scan in CI is the gate.
- It is not installed by `make dev-setup`. The pre-commit hook that `make dev-setup` and `make git-hooks` install runs Pint only (`scripts/git/hooks/pre-commit`). Put the scan line right after its `set -euo pipefail`, without `exec`: the hook exits early when no PHP file is staged, so a line at its end may never run. The line is lost when `make git-hooks` installs a newer version of the file.
