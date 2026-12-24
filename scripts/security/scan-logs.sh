#!/usr/bin/env bash
# Leak scan of a log directory (WP-70, docs/migration/wave-1/WP-70-hardening.md "Logging without personal data"): bot
# tokens, Mini App `initData`, bearer tokens, Uzbek phones and the configured secrets themselves.
#
#   scripts/security/scan-logs.sh <dir>
#
# Reads every file below <dir>, rotated and `.gz` files too, and prints one line per file and pattern with the number of
# matches. It never prints a match, so its output can be sent as it is.
#
# The secret values come from the environment, by the names listed below and every `*_API_KEY`. On a server, export them
# in a subshell that ends with the scan:
#
#   ( set -a; . /path/to/backend/.env; set +a; scripts/security/scan-logs.sh /var/log/nginx/homi )
#
# This process reads them from its own environment: they are in no argument, no file and no output. The last line says
# how many were checked; a name that is not set, or whose value has fewer than 8 characters, is not.
#
# Exit 0 nothing found, 1 something found, 2 a wrong call or a file that could not be read. Needs perl and gzip.

set -euo pipefail

if [ $# -ne 1 ] || [ ! -d "$1" ]; then
    printf 'usage: %s <log directory>\n' "$0" >&2
    exit 2
fi
for tool in perl gzip; do
    command -v "$tool" >/dev/null 2>&1 || { printf 'ERROR missing command: %s\n' "$tool" >&2; exit 2; }
done

# The program comes through file descriptor 3. Only modules of Debian's perl-base are used.
exec perl /dev/fd/3 "$1" 3<<'PERL'
use strict;
use warnings;

my ($root) = @ARGV;
$root =~ s{(?<=.)/+\z}{};

# What App\Logging\RedactSecrets writes in place of a value, and other masks, is not a leak.
my $MASKED = qr/(?:\[(?:redacted|phone|filtered)|\*{3}|null\b)/i;
my $EQ = qr/(?:=|%(?:25)*3D)/i;

# The codes of App\Services\Listings\PhoneMasker. A number without 998 counts only when it is grouped as a phone: nine
# digits in a row are far more often an id. No dot between its groups, or IP addresses would match.
my $codes = join '|', qw(20 33 50 55 77 88 90 91 93 94 95 97 98 99 61 62 65 66 67 69 70 71 72 73 74 75 76 78 79 371);
my $sep = qr/(?:[ \t\-._()]|\xC2\xA0|\xE2\x80[\x89\x90-\x94\xAF]|%20)/;
my $gap = qr/(?:[ \t\-()]|\xC2\xA0|\xE2\x80[\x89\x90-\x94\xAF]|%20)/;

my @patterns = (
    # A UUID after an id is not a token.
    ['bot-token', qr/(?<![0-9])[0-9]{6,12}(?::|%(?:25)*3A)(?![0-9a-f]{8}-[0-9a-f]{4}-)(?=[0-9_-]*[A-Za-z])[A-Za-z0-9_-]{30,50}(?![A-Za-z0-9_-])/i],
    ['init-data', qr/auth_date$EQ[0-9]{9,}|\b(?:initData|init_data|tgWebAppData)\\?["']?\s*(?:=>|[=:]|%(?:25)*3D)\s*\\?["']?(?!$MASKED)[^\s"'\\&,}\]]{8,}/i],
    ['bearer-token', qr/\bBearer\s+(?!$MASKED)[A-Za-z0-9._~+\/|=-]{20,}|(?<![0-9])[0-9]+(?:\||%7C)[A-Za-z0-9_]{40,}/i],
    # The tag and the token of an ad click (`/go/`, the bot's start payload) and the token of a call link (`/call/`).
    ['ad-click', qr/\bfbclid$EQ(?!$MASKED)[A-Za-z0-9_-]+|\bgo_[a-z0-9_]{1,32}--c[a-z0-9]{16}(?![a-z0-9])/i],
    ['call-link', qr{/call/(?!$MASKED)[A-Za-z0-9_.-]{16,}}],
    ['phone-998', qr/(?<![0-9])998$sep{0,3}[0-9]{2}$sep{0,3}[0-9]{3}$sep{0,3}[0-9]{2}$sep{0,3}[0-9]{2}(?![0-9])/],
    ['phone-grouped', qr/(?<![0-9+.:\/-])(?<!998)(?<!998[ \t\-(])\(?(?:$codes)\)?$gap{1,3}[0-9]{3}$gap{1,3}[0-9]{2}$gap{0,3}[0-9]{2}(?![0-9])/],
);

# The names of docs/security/secrets.md and the other secrets of backend/.env.example.
my @names = qw(
    APP_KEY DB_PASSWORD REDIS_PASSWORD MAIL_PASSWORD REVERB_APP_SECRET AWS_SECRET_ACCESS_KEY AWS_BEARER_TOKEN_BEDROCK
    AWS_BEDROCK_SECRET_ACCESS_KEY AWS_BEDROCK_SESSION_TOKEN
    TELEGRAM_BOT_TOKEN TELEGRAM_WEBHOOK_SECRET TELEGRAM_WEBHOOK_SECRET_PREVIOUS
    TELEGRAM_SUPPORT_BOT_TOKEN TELEGRAM_SUPPORT_WEBHOOK_SECRET TELEGRAM_SUPPORT_WEBHOOK_SECRET_PREVIOUS
    TELEGRAM_UPDATES_ENCRYPTION_KEY PHONE_HMAC_PEPPER ERASURE_SUBJECT_KEY SHOWN_POINT_SECRET AUTHOR_KEY_SECRET
    CALL_LINK_SIGNING_KEY CALL_LINK_SIGNING_KEY_PREVIOUS LEGACY_SERVICE_KEY
    LEGACY_RELAY_ID_KEY LEGACY_RELAY_CALLBACK_SECRET LEGACY_RELAY_CALLBACK_SECRET_PREVIOUS
    META_CAPI_ACCESS_TOKEN METRICS_TOKEN
);
my %known = map { $_ => 1 } @names;
push @names, grep { /_API_KEY\z/ && !$known{$_} } sort keys %ENV;

my (@unset, @short);
my $values = 0;
for my $name (@names) {
    my $value = defined $ENV{$name} ? $ENV{$name} : '';
    $value =~ s/^\s+|\s+\z//g;
    $value =~ s/^base64://;
    if ($value eq '') { push @unset, $name; next }
    if (length $value < 8) { push @short, $name; next }
    # As written, URL-encoded and with the slashes of JSON.
    (my $encoded = $value) =~ s/([^A-Za-z0-9._~-])/sprintf '%%%02X', ord $1/ge;
    (my $json = $value) =~ s{/}{\\/}g;
    my %forms = map { $_ => 1 } $value, $encoded, $json;
    my $any = join '|', map { quotemeta } sort { length $b <=> length $a } keys %forms;
    push @patterns, ["value of $name", qr/$any/];
    $values++;
}

my ($files, $total, @unread) = (0, 0);

sub scan {
    my ($path) = @_;
    (my $label = $path) =~ s{^\Q$root\E/}{};
    if ($path =~ /\.(?:bz2|xz|zst|zip|lz4)\z/i) { push @unread, "$label (this compression is not supported)"; return }
    my $gz = $path =~ /\.gz\z/i;
    my $in;
    # Opened first in both cases, so a file without read permission is reported and not taken for an empty one.
    unless (open $in, '<:raw', $path) { push @unread, "$label (no permission)"; return }
    if ($gz) {
        close $in;
        unless (open $in, '-|', 'gzip', '-dc', '--', $path) { push @unread, "$label (gzip did not start)"; return }
        binmode $in;
    }
    my @count = (0) x @patterns;
    while (my $line = <$in>) {
        for my $i (0 .. $#patterns) {
            my $pattern = $patterns[$i][1];
            $count[$i]++ while $line =~ /$pattern/g;
        }
    }
    push @unread, "$label (damaged or cut off)" unless close $in;
    $files++;
    for my $i (0 .. $#patterns) {
        next unless $count[$i];
        $total += $count[$i];
        printf "%8d  %-32s %s\n", $count[$i], $patterns[$i][0], $label;
    }
}

sub walk {
    my ($dir) = @_;
    my $handle;
    unless (opendir $handle, $dir) { push @unread, "$dir/ (no permission)"; return }
    my @entries = sort grep { $_ ne '.' && $_ ne '..' } readdir $handle;
    closedir $handle;
    for my $entry (@entries) {
        my $path = "$dir/$entry";
        if (-d $path) { if (-l $path) { push @unread, "$path/ (a link to a directory: scan it by itself)" } else { walk($path) } }
        elsif (-f $path) { scan($path) }
        elsif (-l $path) { push @unread, "$path (a broken link)" }
    }
}

walk($root);

print "NOT READ  $_\n" for @unread;
print "NOTE  not set, so not checked by value: @unset\n" if @unset;
print "NOTE  shorter than 8 characters, so not checked by value: @short\n" if @short;
printf "%s  %d match(es) in %d file(s); %d secret value(s) checked%s\n",
    ($total ? 'FAIL' : @unread ? 'INCOMPLETE' : 'PASS'), $total, $files, $values, (@unread ? ', ' . @unread . ' path(s) not read' : '');
exit($total ? 1 : @unread ? 2 : 0);
PERL
