<?php

/*
|--------------------------------------------------------------------------
| Metrics endpoint (WP-70)
|--------------------------------------------------------------------------
| `GET /api/internal/metrics`, read by the monitoring scraper only (`MetricsController`). Both checks must pass; every
| other request gets the 404 of an unknown route.
|
| - `token` (METRICS_TOKEN, a secret): the bearer token of the scraper, random, at least 32 bytes outside `local` and
|   `testing` (`security:check`). Blank = the endpoint is off.
| - `allowed_ips` (METRICS_ALLOWED_IPS): the scraper's addresses, comma-separated, single addresses or CIDR ranges, IPv4
|   or IPv6. An entry that is neither is dropped; blank = nobody.
*/

return [
    'token' => trim((string) env('METRICS_TOKEN', '')),

    'allowed_ips' => array_values(array_filter(
        array_map(trim(...), explode(',', (string) env('METRICS_ALLOWED_IPS', ''))),
        static function (string $entry): bool {
            $parts = explode('/', $entry, 2);
            $mask = $parts[1] ?? null;

            if (filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
                return false;
            }

            return $mask === null || (ctype_digit($mask) && (int) $mask <= (str_contains($parts[0], ':') ? 128 : 32));
        },
    )),
];
