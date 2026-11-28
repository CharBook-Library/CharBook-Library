<?php

$remoteFileHosts = array_values(array_filter(array_map(
    static fn (string $host): string => strtolower(trim($host)),
    explode(',', (string) env('REMOTE_FILE_ALLOWED_HOSTS', 'www.gutenberg.org'))
)));

return [
    // Exact hosts only. Wildcards and literal IP addresses are intentionally unsupported.
    'remote_file_hosts' => $remoteFileHosts,
    'remote_file_max_bytes' => (int) env('REMOTE_FILE_MAX_BYTES', 150 * 1024 * 1024),
    'remote_file_mirrors' => [
        'www.gutenberg.org' => 'gutenberg.pglaf.org',
        'gutenberg.org' => 'gutenberg.pglaf.org',
    ],
];
