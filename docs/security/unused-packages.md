# Review of unused packages (SEC-REQ-049)

Read on 2026-12-24 by searching the source for the packages' namespaces and imports; nothing was built or removed. **Decided on 2026-12-24: nothing is removed (DEC-150).** The proposals below stay as a record. **Removing a package is a dependency change and needs the first developer's approval** (`docs/handoff/parallel-work.md` §4).

## Backend (`backend/composer.json`)

| Package | Used by | Proposal |
|---|---|---|
| `laravel/scout` | nothing in `app`, `config`, `routes`, `bootstrap` or `tests` | remove, or keep for the search of Wave 2 with a word from the first developer |
| `laravel/socialite` | nothing | remove: users sign in through Telegram only |
| `laravel/mcp` | nothing in the application. `laravel/boost` (development) may bring its own copy: check with `composer why` first | move out of `require` if nothing on a server needs it |
| `laravel/reverb` | no event of the application is broadcast; `config/reverb.php` and `routes/channels.php` come from the starter kit | keep until the first real-time feature is decided; it must not listen on a server before that |
| `inertiajs/inertia-laravel`, `laravel/wayfinder` | the frozen starter interface only (ADR-0002) | remove together with that interface (KI-8) |
| `laravel/tinker` | the console of a developer or an operator | keep |
| `laravel/pulse`, `laravel/telescope`, `laravel/horizon` | the dashboards; Telescope is off on production before real users | keep |
| the other packages of `require` | the application | keep |

`require-dev` never reaches a server (`composer install --no-dev`): `laravel/sail` is used by nothing and may go, the others are tools.

## Frontend

| Package | Used by | Proposal |
|---|---|---|
| `@radix-ui/react-toggle` (`@homi/ui`) | no import | remove; `ToggleGroup` imports `react-toggle-group` |
| `@radix-ui/react-tabs`, `@radix-ui/react-toggle-group` (`@homi/ui`) | the components `Tabs` and `ToggleGroup`, which neither the Mini App nor the landing imports | remove with the two components, or keep them for `arm` |
| the other dependencies of `app`, `landing` and `packages/*` | imported | keep |

A package that no page imports adds nothing to a bundle, so this is upkeep and audit noise, not a leak.
