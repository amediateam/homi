<?php

namespace App\Services\Photos;

use CurlHandle;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\IpUtils;

class PhotoDownloader
{
    /** A busy host leaves the photo pending for the next poll. */
    public function download(#[\SensitiveParameter] string $url): ?string
    {
        // Limit the entire authority to one DNS name and an optional literal port.
        if (! preg_match('~\Ahttps://([a-z0-9.-]+\.[a-z][a-z0-9-]*)(?::443)?(?:[/?#]|$)~iD', $url, $match)
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || str_contains($url, '\\')) {
            throw new PhotoFailure('invalid_url');
        }

        $host = strtolower($match[1]);
        if (! in_array($host, Config::array('photos.hosts'), true)) {
            throw new PhotoFailure('foreign_host');
        }

        $addresses = $this->resolve($host);
        if ($addresses === []) {
            throw new PhotoFailure('dns', true);
        }

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                throw new PhotoFailure('unsafe_address');
            }
        }

        for ($slot = 0; $slot < 3; $slot++) {
            $lock = Cache::lock("photos:host:{$host}:{$slot}", 45);
            if ($lock->get()) {
                try {
                    return $this->request($url, $host, $addresses[0]);
                } finally {
                    $lock->release();
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    protected function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if ($records === false) {
            return [];
        }

        return [...array_column($records, 'ip'), ...array_column($records, 'ipv6')];
    }

    private function isPublic(string $address): bool
    {
        // GLOBAL_RANGE alone accepts multicast and several IPv4-embedding prefixes.
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($address, IpUtils::PRIVATE_SUBNETS)
            && ! IpUtils::checkIp($address, ['168.63.129.16', '2001::/23', '3fff::/20'])
            && (! str_contains($address, ':') || IpUtils::checkIp($address, '2000::/3'));
    }

    private function request(#[\SensitiveParameter] string $url, string $host, string $address): string
    {
        $pin = str_contains($address, ':') ? "[{$address}]" : $address;
        $limit = Config::integer('photos.max_bytes');
        $bytes = '';
        $oversize = false;
        [$status, $error] = $this->transfer([
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_DISALLOW_USERNAME_IN_URL => true,
            CURLOPT_RESOLVE => ["{$host}:443:{$pin}"],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'HOMI/1.0',
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, #[\SensitiveParameter] string $chunk) use (&$bytes, &$oversize, $limit): int {
                if (strlen($bytes) + strlen($chunk) > $limit) {
                    $oversize = true;

                    return 0;
                }

                $bytes .= $chunk;

                return strlen($chunk);
            },
        ]);

        if ($oversize) {
            throw new PhotoFailure('too_large');
        }

        if ($status !== 0 && $status !== 200) {
            throw new PhotoFailure("http_{$status}", $status === 429 || ($status >= 500 && $status < 600));
        }

        if ($error !== 0 || $status === 0) {
            throw new PhotoFailure('transfer', in_array($error, [
                CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT,
                CURLE_PARTIAL_FILE, CURLE_SEND_ERROR, CURLE_RECV_ERROR, CURLE_GOT_NOTHING, CURLE_SSL_CONNECT_ERROR,
            ], true));
        }

        return $bytes;
    }

    /**
     * @param  array<int, mixed>  $options
     * @return array{int, int} HTTP status and cURL error number
     */
    protected function transfer(#[\SensitiveParameter] array $options): array
    {
        $handle = curl_init();
        if ($handle === false || ! curl_setopt_array($handle, $options)) {
            throw new PhotoFailure('curl_setup');
        }

        curl_exec($handle);

        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), curl_errno($handle)];
    }
}
