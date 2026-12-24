#!/usr/bin/env bash
# Installs the git hooks of scripts/git/hooks (ADR-0010): pre-push refuses `main`, pre-commit runs Pint on staged PHP.
#
#   scripts/git/install-hooks.sh              # install or update; a second run changes nothing
#   scripts/git/install-hooks.sh --check      # PASS / WARN per hook; exit 1 when one is missing, outdated or not used
#   scripts/git/install-hooks.sh --uninstall  # remove our hooks, leave any other
#
# The hooks are copied into the hooks directory of the repository, which all linked worktrees share. A copy also works
# while a branch without scripts/git is checked out; after a change of a hook the installer has to run again.
# A hook without our marker line is never overwritten or removed.

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
source_dir="$root/scripts/git/hooks"
hooks="pre-push pre-commit"
marker="# homi-git-hook "

ok()   { printf 'PASS  %s\n' "$*"; }
warn() { printf 'WARN  %s\n' "$*"; }
die()  { printf 'ERROR %s\n' "$*" >&2; exit 1; }

exists() { [ -e "$1" ] || [ -L "$1" ]; }
ours()   { [ -f "$1" ] && grep -q "^$marker" "$1"; }

common_dir="$(git -C "$root" rev-parse --path-format=absolute --git-common-dir)" || die "$root is not a git checkout"
target_dir="$common_dir/hooks"
# With core.hooksPath git reads its hooks elsewhere, and ours would be installed but never run.
active_dir="$(git -C "$root" rev-parse --path-format=absolute --git-path hooks)"

install_hooks() {
    [ "$active_dir" = "$target_dir" ] || die "core.hooksPath points to $active_dir, so git would not run hooks from $target_dir. Unset it, or add scripts/git/hooks there by hand. Nothing was changed."
    # All or nothing: look at every hook before the first one is written.
    for name in $hooks; do
        if exists "$target_dir/$name" && ! ours "$target_dir/$name"; then
            die "$target_dir/$name is not a HOMI hook and stays as it is. Move it away or merge it by hand, then run this again. Nothing was changed."
        fi
    done
    mkdir -p "$target_dir"
    for name in $hooks; do
        if [ -x "$target_dir/$name" ] && cmp -s "$source_dir/$name" "$target_dir/$name"; then
            ok "$name hook is up to date"
            continue
        fi
        cp "$source_dir/$name" "$target_dir/.$name.new"
        chmod 755 "$target_dir/.$name.new"
        mv -f "$target_dir/.$name.new" "$target_dir/$name"
        ok "$name hook installed in $target_dir"
    done
}

check_hooks() {
    missing=0
    if [ "$active_dir" != "$target_dir" ]; then
        warn "core.hooksPath points to $active_dir: git does not run the hooks of $target_dir"
        missing=1
    fi
    for name in $hooks; do
        if ! exists "$target_dir/$name"; then
            warn "$name hook is not installed → make git-hooks"
        elif ! ours "$target_dir/$name"; then
            warn "$name hook is not HOMI's ($target_dir/$name) → move it away, then make git-hooks"
        elif [ ! -x "$target_dir/$name" ] || ! cmp -s "$source_dir/$name" "$target_dir/$name"; then
            warn "$name hook differs from scripts/git/hooks/$name of this checkout → make git-hooks"
        else
            ok "$name hook installed"
            continue
        fi
        missing=1
    done
    return "$missing"
}

uninstall_hooks() {
    for name in $hooks; do
        if ! exists "$target_dir/$name"; then
            ok "$name hook is not installed"
        elif ours "$target_dir/$name"; then
            rm -f "$target_dir/$name"
            ok "$name hook removed"
        else
            warn "$name hook is not HOMI's and stays: $target_dir/$name"
        fi
    done
}

case "${1:-}" in
    "")          install_hooks ;;
    --check)     check_hooks ;;
    --uninstall) uninstall_hooks ;;
    *)           die "usage: $(basename "$0") [--check | --uninstall]" ;;
esac
