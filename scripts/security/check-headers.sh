#!/usr/bin/env bash
# Header check of a server environment (WP-70, docs/migration/wave-1/WP-70-hardening.md "Headers, CSP, CORS"): requests
# the addresses of docs/security/headers.<env>.txt and compares the answers with the rules below each of them.
#
#   scripts/security/check-headers.sh staging
#   scripts/security/check-headers.sh production
#
# It sends GET requests only, follows no redirect and stores nothing. The production track runs it (DEC-45: staging
# first, then production). The file holds the target state of the specification, not a copy of what the servers send.
#
# The file: an address line, then its rules, indented.
#
#   GET <address> <status>
#     send <Header>: <value>   a header of the request
#     same <Header>: <value>   present, and every copy of it has exactly this value (nginx may repeat the app's header)
#     has <Header>: <text>     present, and every copy contains this text; without a text any value will do
#     not <Header>: <text>     no copy contains this text; the header may be missing
#     none <Header>            missing
#     csp <directive> <source> …    exactly one enforced policy, whose directive holds these sources (`*` at the end of
#                                   a source: any rest)
#     nocsp <directive> <source> …  the directive holds none of these sources
#     fresh <Header>           a second request answers with another value (a nonce)
#
# Exit 0 every rule holds, 1 a rule is broken or a host did not answer, 2 a wrong call. Needs curl and perl.

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

case "${1:-}" in
    staging | production) [ $# -eq 1 ] || set -- ;;
    *) set -- ;;
esac
if [ $# -ne 1 ]; then
    printf 'usage: %s staging|production\n' "$0" >&2
    exit 2
fi
for tool in curl perl; do
    command -v "$tool" >/dev/null 2>&1 || { printf 'ERROR missing command: %s\n' "$tool" >&2; exit 2; }
done
expected="$root/docs/security/headers.$1.txt"
[ -f "$expected" ] || { printf 'ERROR missing file: %s\n' "$expected" >&2; exit 2; }

exec perl /dev/fd/3 "$expected" 3<<'PERL'
use strict;
use warnings;

my ($file) = @ARGV;
sub stop { print STDERR "ERROR $_[0]\n"; exit 2 }

# --- The expectations -----------------------------------------------------------------------------------------------

my @requests;
open my $in, '<', $file or stop("cannot read $file");
while (my $line = <$in>) {
    $line =~ s/\s+\z//;
    next if $line =~ /^\s*(?:#|\z)/;
    if ($line =~ /^GET (https?:\/\/\S+) ([1-5][0-9][0-9])\z/) {
        push @requests, { url => $1, status => $2, send => [], rules => [] };
        next;
    }
    my $request = $requests[-1];
    stop("$file:$.: a rule needs an address line above it") unless $request && $line =~ /^\s+\S/;
    if ($line =~ /^\s+send ([A-Za-z0-9-]+: .+)\z/) { push @{ $request->{send} }, $1 }
    elsif ($line =~ /^\s+(same|not) ([A-Za-z0-9-]+): (.+)\z/ || $line =~ /^\s+(has) ([A-Za-z0-9-]+)(?:: (.+))?\z/
        || $line =~ /^\s+(none|fresh) ([A-Za-z0-9-]+)\z/ || $line =~ /^\s+(csp|nocsp) ([a-z-]+) (.+)\z/) {
        push @{ $request->{rules} }, [$1, $2, defined $3 ? $3 : ''];
    }
    else { stop("$file:$.: not a rule") }
}
close $in;
stop("$file has no address") unless @requests;

# --- Requests -------------------------------------------------------------------------------------------------------

# (status, { lower-case name => [values] }), or an empty list when there was no answer.
sub ask {
    my ($request) = @_;
    my @command = ('curl', '-q', '--silent', '--show-error', '--max-time', '20', '--output', '/dev/null', '--dump-header', '-',
        map({ ('--header', $_) } @{ $request->{send} }), '--', $request->{url});
    open my $curl, '-|', @command or stop('curl did not start');
    my ($status, %headers);
    while (my $line = <$curl>) {
        $line =~ s/\r?\n\z//;
        # A later status line replaces an interim answer (103 Early Hints).
        if ($line =~ m{^HTTP/\S+ ([0-9]{3})}) { $status = $1; %headers = () }
        elsif ($line =~ /^([^:\s]+):\s*(.*?)\s*\z/) { push @{ $headers{ lc $1 } }, $2 }
    }
    return () unless close $curl and defined $status;
    return ($status, \%headers);
}

sub broken {
    my ($request, $headers, $kind, $name, $want) = @_;
    if ($kind eq 'csp' || $kind eq 'nocsp') {
        my @policies = @{ $headers->{'content-security-policy'} || [] };
        return scalar(@policies) . ' enforced Content-Security-Policy headers instead of 1' if @policies != 1;
        return 'two policies in one Content-Security-Policy header' if $policies[0] =~ /,/;
        my ($directive) = grep { /^\s*\Q$name\E(?:\s|\z)/ } split /;/, $policies[0];
        my @sources = defined $directive ? split(' ', $directive) : ();
        shift @sources;
        for my $source (split ' ', $want) {
            (my $prefix = $source) =~ s/\*\z//;
            my $held = grep { $source eq $prefix ? $_ eq $source : index($_, $prefix) == 0 } @sources;
            return "$name does not hold $source" if $kind eq 'csp' && !$held;
            return "$name holds $source" if $kind eq 'nocsp' && $held;
        }
        return undef;
    }
    my @values = @{ $headers->{ lc $name } || [] };
    return @values ? "$name is sent: @values" : undef if $kind eq 'none';
    if ($kind eq 'not') { return (grep { index($_, $want) >= 0 } @values) ? "$name holds $want" : undef }
    return "$name is missing" unless @values;
    if ($kind eq 'same') { return (grep { $_ ne $want } @values) ? "$name is [" . join('] and [', @values) . "] instead of [$want]" : undef }
    if ($kind eq 'has') { return (grep { index($_, $want) < 0 } @values) ? "$name is [" . join('] and [', @values) . "] without [$want]" : undef }
    my (undef, $again) = ask($request);
    return 'the second request had no answer' unless $again;
    return join("\n", @values) eq join("\n", @{ $again->{ lc $name } || [] }) ? "$name has the same value twice" : undef;
}

my ($checked, $failed) = (0, 0);
for my $request (@requests) {
    my ($status, $headers) = ask($request);
    if (!defined $status) {
        $failed++;
        print "FAIL  $request->{url}  no answer\n";
        next;
    }
    my @problems = $status eq $request->{status} ? () : ("status $status instead of $request->{status}");
    for my $rule (@{ $request->{rules} }) {
        $checked++;
        my $problem = broken($request, $headers, @$rule);
        push @problems, $problem if defined $problem;
    }
    $failed += @problems;
    print @problems ? "FAIL  $request->{url}\n" : "PASS  $request->{url}\n";
    print "      $_\n" for @problems;
}
printf "%d address(es), %d rule(s), %d problem(s)\n", scalar @requests, $checked, $failed;
exit($failed ? 1 : 0);
PERL
