# Dependency audit exceptions

Purpose: the advisories the CI audits may ignore, each for a limited time, and the open ones that are not ignored (WP-70, "Dependency audit").

## The audits

| Workflow | Command | Blocks a merge |
|---|---|---|
| `backend.yml` | `composer audit --locked --abandoned=report --ignore-severity=low --ignore-severity=medium` | yes: high, critical, and an advisory without a severity |
| `frontend.yml` | `pnpm audit --prod --audit-level=high` | yes: high and critical in what the apps run with |
| `frontend.yml` | `pnpm audit --audit-level=high` (development tools too) | not yet, see "Open findings" |

## How to add an exception

An update comes first. An exception is for an advisory without a usable fix, or one that cannot be reached in HOMI, and it needs all of these in one PR:

1. A row in the table below. The owner is a person, and the expiry is at most 90 days ahead.
2. The setting that makes the audit skip it, with the same id:
   - PHP: `config.audit.ignore` in `backend/composer.json`, an object of `"<advisory id>": "<reason>"`;
   - JavaScript: `auditConfig.ignoreGhsas` in `frontend/pnpm-workspace.yaml`, a list of GHSA ids. `pnpm audit --ignore <id>` writes it, so it is not a dry run.

The tools do not know the expiry. On that date the owner removes the row and the setting, or renews both in a new PR with a new reason.

## Exceptions

| Advisory | Package and version | Severity | Why it is accepted | Owner | Added | Expires |
|---|---|---|---|---|---|---|

None.

## Open findings

Found on 2026-12-24 by `pnpm audit`. `composer audit` and `pnpm audit --prod` found nothing. None of these packages is part of what the apps run with: they come with `eslint`.

| Advisory | Package and version | Severity | Fixed in |
|---|---|---|---|
| GHSA-ghv9-86vm-4v8m | `cross-spawn` 7.0.6 | critical (Windows only) | 7.1.0 |
| GHSA-m6qr-m48x-3xhh | `cross-spawn` 7.0.6 | high (Windows only) | 7.1.0 |
| GHSA-w3gc-668g-rf8f | `cross-spawn` 7.0.6 | high (Windows only) | 7.1.1 |
| GHSA-g3hv-75wg-m249 | `minimatch` 10.2.6 | moderate | 11.0.1 |
| GHSA-c859-jr93-m5j4 | `minimatch` 10.2.6 | moderate | 11.0.8 |

`eslint` asks for `cross-spawn` `^7.0.6`, so 7.1.1 needs only an update of `frontend/pnpm-lock.yaml`. After it, make the full audit of `frontend.yml` the blocking one. `minimatch` 11 is outside eslint's range (`^10.2.6`) and waits for eslint; moderate advisories do not fail the audit.
