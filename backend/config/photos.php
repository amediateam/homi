<?php

return [
    'hosts' => array_values(array_filter(array_map(
        static fn (string $host): string => strtolower(trim($host)),
        explode(',', (string) env('INTAKE_MEDIA_HOSTS', '')),
    ))),
];
