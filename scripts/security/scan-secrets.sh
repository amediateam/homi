#!/usr/bin/env bash
# Secret scan (WP-70, docs/migration/wave-1/WP-70-hardening.md "Secrets inventory"): the shapes of bot tokens, provider
# keys and private keys, env and key files, and the secret names of the inventory followed by a value.
#
#   scripts/security/scan-secrets.sh tree                       # every tracked file, as it is in the working tree
#   scripts/security/scan-secrets.sh commits origin/main..HEAD  # every version of a file those commits wrote
#   scripts/security/scan-secrets.sh bundle [app landing arm]   # the client output of `next build`, all three by default
#   scripts/security/scan-secrets.sh --no-allow-list tree       # also what the allow-list accepts (to review its rows)
#
# It prints file, line and the name of the pattern, never the text that matched. Synthetic values are accepted by the
# rows of scripts/security/secret-allowlist.txt: a path, a pattern and the most findings that path may have.
#
# `commits` reads whole files as each commit left them, so a secret that a later commit removes is still found: it is
# in the history and has to be rotated.
#
# `bundle` reads what a browser can load (`.next/static` and the prerendered pages and payloads) and fails on a
# NEXT_PUBLIC_ name without a row in docs/security/public-env.md. Next.js replaces `process.env.NEXT_PUBLIC_X` by its
# value, so a name that is set leaves no trace in the output; the tracked sources of frontend/ are therefore checked for
# names too.
#
# Exit 0 clean, 1 findings, 2 a wrong call or something that could not be read. Needs git and perl (macOS and Ubuntu
# have both).

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
self="$root/scripts/security/$(basename "${BASH_SOURCE[0]}")"
cd "$root"

usage() {
    sed -n '5,8p' "$self" | sed 's/^# *//' >&2
    exit 2
}

for tool in git perl; do
    command -v "$tool" >/dev/null 2>&1 || { printf 'ERROR missing command: %s\n' "$tool" >&2; exit 2; }
done

allow_list="scripts/security/secret-allowlist.txt"
if [ "${1:-}" = "--no-allow-list" ]; then
    allow_list=""
    shift
fi

mode="${1:-}"
[ $# -gt 0 ] && shift
case "$mode" in
    tree) [ $# -eq 0 ] || usage ;;
    commits)
        [ $# -eq 1 ] || usage
        case "$1" in -*) usage ;; *..*) ;; *) usage ;; esac
        ;;
    bundle) [ $# -gt 0 ] || set -- app landing arm ;;
    *) usage ;;
esac

# The program comes through file descriptor 3, so standard input stays free and nothing is written to disk.
exec perl /dev/fd/3 "$mode" "$allow_list" "$@" 3<<'PERL'
use strict;
use warnings;
use File::Find ();
use IPC::Open2 ();

my ($mode, $allow_file, @args) = @ARGV;
my $PUBLIC_ENV = 'docs/security/public-env.md';

sub stop { print STDERR "ERROR $_[0]\n"; exit 2 }

# --- Patterns -----------------------------------------------------------------------------------------------------

# Left-anchored, because built bundles hold base64 and long identifiers in which an unanchored prefix would match.
my $L = qr/(?<![A-Za-z0-9_+\/=-])/;

my @shapes = (
    # The part after the colon is 35 characters today; a UUID after an id is not a token.
    ['telegram-bot-token', qr/(?<![0-9])[0-9]{6,12}:(?![0-9a-f]{8}-[0-9a-f]{4}-)(?=[0-9_-]*[A-Za-z])[A-Za-z0-9_-]{30,50}(?![A-Za-z0-9_-])/],
    ['private-key', qr/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY(?: BLOCK)?-----/],
    ['google-api-key', qr/${L}AIza[0-9A-Za-z_-]{35}(?![0-9A-Za-z_-])/],
    ['google-oauth-secret', qr/${L}GOCSPX-[0-9A-Za-z_-]{20,}/],
    # OpenAI, Anthropic, OpenRouter, DeepSeek and others share the prefix.
    ['sk-provider-key', qr/${L}sk-(?=[A-Za-z_-]*[0-9])[A-Za-z0-9_-]{30,}/],
    ['groq-api-key', qr/${L}gsk_[A-Za-z0-9]{40,}/],
    ['xai-api-key', qr/${L}xai-[A-Za-z0-9]{40,}/],
    ['elevenlabs-api-key', qr/${L}sk_[0-9a-f]{40,}/],
    ['jina-api-key', qr/${L}jina_[A-Za-z0-9_-]{40,}/],
    ['posthog-personal-key', qr/${L}ph[xs]_[A-Za-z0-9]{30,}/],
    ['meta-access-token', qr/${L}EAA[A-Za-z0-9]{80,}(?![A-Za-z0-9+\/=_-])/],
    ['aws-access-key-id', qr/${L}(?:AKIA|ASIA)[0-9A-Z]{16}(?![A-Za-z0-9])/],
    ['github-token', qr/${L}(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{50,})/],
    ['slack-token', qr/${L}xox[abposr]-[A-Za-z0-9-]{20,}/],
    ['npm-token', qr/${L}npm_[A-Za-z0-9]{36}(?![A-Za-z0-9])/],
    ['laravel-key', qr/base64:[A-Za-z0-9+\/]{43}=/],
);

# The names of the inventory (docs/security/secrets.md) and the other secrets of backend/.env.example. `*_API_KEY`
# covers every provider of backend/config/ai.php.
my $names = join '|', qw(
    APP_KEY APP_PREVIOUS_KEYS DB_PASSWORD REDIS_PASSWORD MAIL_PASSWORD REVERB_APP_SECRET AWS_SECRET_ACCESS_KEY
    AWS_BEARER_TOKEN_BEDROCK AWS_BEDROCK_SECRET_ACCESS_KEY AWS_BEDROCK_SESSION_TOKEN
    TELEGRAM_BOT_TOKEN TELEGRAM_WEBHOOK_SECRET TELEGRAM_WEBHOOK_SECRET_PREVIOUS
    TELEGRAM_SUPPORT_BOT_TOKEN TELEGRAM_SUPPORT_WEBHOOK_SECRET TELEGRAM_SUPPORT_WEBHOOK_SECRET_PREVIOUS
    TELEGRAM_UPDATES_ENCRYPTION_KEY PHONE_HMAC_PEPPER ERASURE_SUBJECT_KEY SHOWN_POINT_SECRET AUTHOR_KEY_SECRET
    CALL_LINK_SIGNING_KEY CALL_LINK_SIGNING_KEY_PREVIOUS LEGACY_SERVICE_KEY
    LEGACY_RELAY_ID_KEY LEGACY_RELAY_CALLBACK_SECRET LEGACY_RELAY_CALLBACK_SECRET_PREVIOUS
    META_CAPI_ACCESS_TOKEN METRICS_TOKEN
), '[A-Z][A-Z0-9_]*_API_KEY';
my $NAME = qr/(?<![A-Z0-9_])(?:$names)(?![A-Za-z0-9_])/;
my $VALUE = qr/[^\s"'`\\]{8,}/;

# NAME=value (an env file, a command) | NAME = "value" | 'NAME' => 'value', "NAME": "value", ('NAME', 'value')
# | NAME: value (YAML) | name="NAME" value="value" (XML).
my @named = (
    qr/$NAME=($VALUE)/,
    qr/$NAME["']?\s*(?:=>|=|:|,)\s*["']($VALUE)/,
    qr/^[ \t]*$NAME:[ \t]+($VALUE)[ \t]*$/m,
    qr/$NAME["']\s+value\s*=\s*["']($VALUE)/,
);

# A reference, a placeholder, another variable's name or a config key (`telegram.bot.token`) is not a value.
sub placeholder {
    my ($value) = @_;
    return 1 if $value =~ /^[a-z_]+(?:\.[a-z_]+)+$/;
    return $value =~ /^[\$<{%\[(*,]/ || $value =~ /\$[({]|\.\.\.|\x{2026}|\xE2\x80\xA6/ || $value =~ /^[A-Z][A-Z0-9]*_[A-Z0-9_]+$/;
}

sub line_of { my ($text, $at) = @_; return 1 + (substr($$text, 0, $at) =~ tr/\n//) }

# [pattern name, line] of every finding in a text; the matched text never leaves this function.
sub findings {
    my ($text) = @_;
    my %found;
    for my $shape (@shapes) {
        my ($name, $pattern) = @$shape;
        $found{"$name\0" . $-[0]} = [$name, line_of($text, $-[0])] while $$text =~ /$pattern/g;
    }
    for my $pattern (@named) {
        while ($$text =~ /$pattern/g) {
            next if placeholder($1);
            $found{"named-secret\0" . $-[1]} = ['named-secret', line_of($text, $-[1])];
        }
    }
    return sort { $a->[1] <=> $b->[1] || $a->[0] cmp $b->[0] } values %found;
}

# A file that must not be in the repository, whatever it holds.
sub forbidden_name {
    my ($path) = @_;
    my ($base) = $path =~ m{([^/]+)\z};
    return 'env-file' if ($base =~ /^\.env(?:\..+)?\z/ && $base ne '.env.example') || $base =~ /^envprod/i;
    return 'key-file' if $base =~ /^(?:key\.md|id_(?:rsa|dsa|ecdsa|ed25519))\z/i || $base =~ /\.(?:pem|key|p12|pfx|jks|keystore|htpasswd)\z/i;
    return undef;
}

# --- Findings and the allow-list ------------------------------------------------------------------------------------

my (%allowed, %used, %count, @report, $files);
$files = 0;

if ($allow_file ne '') {
    open my $in, '<', $allow_file or stop("cannot read $allow_file");
    while (my $row = <$in>) {
        next if $row =~ /^\s*(?:#|$)/;
        my ($path, $pattern, $most, $reason) = map { s/^\s+|\s+$//gr } split /\|/, $row, 4;
        stop("$allow_file:$.: a row is path | pattern | most findings | reason")
            unless defined $reason && $reason ne '' && $most =~ /^[1-9][0-9]*\z/;
        $allowed{"$path\0$pattern"} = $most;
    }
    close $in;
}

# `$label` is where the finding is printed, `$path` the file's path in the repository, which the allow-list names.
sub check {
    my ($label, $path, $text) = @_;
    $files++;
    my %by;
    if (my $kind = forbidden_name($path)) { push @{ $by{$kind} }, 0 }
    if (index($$text, "\0") < 0) { push @{ $by{ $_->[0] } }, $_->[1] for findings($text) }
    for my $kind (sort keys %by) {
        my $lines = $by{$kind};
        my $most = $allowed{"$path\0$kind"};
        if (defined $most) {
            $used{"$path\0$kind"} = 1;
            next if @$lines <= $most;
        }
        push @report, map { $label . ($_ ? ":$_" : '') . "  $kind" } @$lines;
    }
}

sub read_file {
    my ($path) = @_;
    open my $in, '<:raw', $path or stop("cannot read $path");
    local $/;
    my $text = <$in>;
    return defined $text ? $text : '';
}

sub git_lines {
    open my $git, '-|', 'git', '-c', 'core.quotePath=false', @_ or stop('git did not start');
    binmode $git;
    local $/ = "\0";
    my @items = <$git>;
    close $git or stop("git $_[0] failed");
    chomp @items;
    return @items;
}

# --- Modes ----------------------------------------------------------------------------------------------------------

my $scope;

if ($mode eq 'tree') {
    for my $path (git_lines('ls-files', '-z')) {
        if (-l $path) { my $target = readlink $path; check($path, $path, \$target) }
        elsif (-f $path) { my $text = read_file($path); check($path, $path, \$text) }
    }
    for my $row (sort keys %allowed) {
        my ($path, $kind) = split /\0/, $row;
        print "NOTE  allow-list row without a finding: $path | $kind\n" unless $used{$row};
    }
    $scope = "$files tracked files";
}
elsif ($mode eq 'commits') {
    # One raw record per file a commit wrote; `-c` gives a merge only the files that differ from every parent, so what
    # it brings from the base is not scanned and a secret typed while solving a conflict is.
    my ($commit, $commits, @blobs, %seen) = ('', 0);
    my @items = git_lines('log', '-c', '--raw', '--no-abbrev', '-z', '--no-renames', '--format=tformat:%x01%H', $args[0], '--');
    while (@items) {
        my $item = shift @items;
        if ($item =~ /\x01([0-9a-f]{40,64})/) { $commit = $1; $commits++; next }
        next unless $item =~ /^\s*(:+)(.*)\z/s;
        my ($parents, @fields) = (length $1, split / /, $2);
        my $path = shift @items;
        my ($file_mode, $blob) = @fields[$parents, 2 * $parents + 1];
        next if $blob =~ /^0+\z/ || $file_mode eq '160000' || $seen{"$blob\0$path"}++;
        push @blobs, [$commit, $path, $blob];
    }
    my $pid = IPC::Open2::open2(my $from, my $to, 'git', 'cat-file', '--batch');
    binmode $from;
    for my $entry (@blobs) {
        my ($at, $path, $blob) = @$entry;
        print {$to} "$blob\n";
        my $head = <$from>;
        my ($size) = defined $head ? $head =~ /^\S+ blob (\d+)$/ : ();
        stop("cannot read $path of commit " . substr($at, 0, 10)) unless defined $size;
        my $text = '';
        my $left = $size + 1;
        while ($left > 0) {
            my $got = read $from, $text, $left, length $text;
            stop("cannot read $path of commit " . substr($at, 0, 10)) unless $got;
            $left -= $got;
        }
        chop $text;
        check(substr($at, 0, 10) . ":$path", $path, \$text);
    }
    close $to;
    waitpid $pid, 0;
    $scope = "$files file versions in $commits commits";
}
else {
    my %public;
    open my $in, '<', $PUBLIC_ENV or stop("cannot read $PUBLIC_ENV");
    while (<$in>) { $public{$1} = 1 if /^\|\s*`(NEXT_PUBLIC_[A-Z0-9_]+)`\s*\|/ }
    close $in;
    stop("$PUBLIC_ENV has no row that starts with a NEXT_PUBLIC_ name") unless %public;

    my $name = qr/(NEXT_PUBLIC_[A-Z0-9_]*[A-Z0-9])/;
    my $unknown = sub {
        my ($label, $text, $pattern) = @_;
        my %once;
        while ($$text =~ /$pattern/g) {
            next if $public{$1} || $once{$1}++;
            push @report, "$label:" . line_of($text, $-[1]) . "  public-env-name (no row in $PUBLIC_ENV)";
        }
    };

    for my $app (@args) {
        my $next = "frontend/$app/.next";
        stop("no production build in $next: run pnpm --filter $app build first") unless -f "$next/BUILD_ID" && -d "$next/static";
        my @client;
        # The client output, as in frontend/app/scripts/check-bundle.mjs: the static files and the prerendered pages.
        File::Find::find({ no_chdir => 1, wanted => sub { push @client, $_ if -f $_ } }, "$next/static");
        File::Find::find({ no_chdir => 1, wanted => sub { push @client, $_ if -f $_ && /\.(?:html|rsc|body|meta)\z/ } }, "$next/server/app")
            if -d "$next/server/app";
        for my $path (sort @client) {
            my $text = read_file($path);
            check($path, $path, \$text);
            $unknown->($path, \$text, $name) if index($text, "\0") < 0;
        }
    }

    for my $path (git_lines('ls-files', '-z', '--', 'frontend')) {
        next unless -f $path;
        if ($path =~ /\.env\.example\z/) {
            my $text = read_file($path);
            $unknown->($path, \$text, qr/^#?[ \t]*$name=/m);
        }
        elsif ($path =~ /\.(?:ts|tsx|js|jsx|mjs|cjs|mts|cts)\z/) {
            my $text = read_file($path);
            $unknown->($path, \$text, qr/\benv(?:\??\.|\[["'])$name/);
        }
    }
    $scope = "$files client files of @args";
}

print "$_\n" for @report;
if (@report) {
    printf "FAIL  %d finding(s) in %s\n", scalar @report, $scope;
    print "A real secret must be rotated, not only removed. A synthetic value gets a reviewed row in scripts/security/secret-allowlist.txt.\n"
        if grep { !/public-env-name/ } @report;
    exit 1;
}
print "PASS  no secret in $scope\n";
PERL
