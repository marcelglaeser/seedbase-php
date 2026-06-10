<?php

declare(strict_types=1);

return [
    /*
     * API token. Resolved by SeedbaseClient in this order if left null:
     * constructor arg → SEEDBASE_TOKEN env → ~/.seedbase/config.json.
     * Personal/secret keys look like "dr_sk_...".
     */
    'token' => env('SEEDBASE_TOKEN'),

    /*
     * Base URL of the SeedBase API. Override for self-hosted / staging.
     */
    'api_url' => env('SEEDBASE_API_URL', \Seedbase\SeedbaseClient::API_URL),

    /*
     * Per-request HTTP timeout in seconds.
     */
    'request_timeout' => (float) env('SEEDBASE_REQUEST_TIMEOUT', 30),

    /*
     * Defaults used by SeedbaseSeeder.
     */
    'project' => env('SEEDBASE_PROJECT'),
    'seed' => env('SEEDBASE_SEED') !== null ? (int) env('SEEDBASE_SEED') : null,
];
