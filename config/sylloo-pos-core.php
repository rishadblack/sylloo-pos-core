<?php

return [
    /*
     * Load the till's migrations from the package (the tables of the PC till, unchanged). Turn off only when an app
     * publishes them (`php artisan vendor:publish --tag=sylloo-pos-core-migrations`).
     */
    'migrations' => true,

    /*
     * A fresh start (LocalDataReset) also removes these folders under storage_path(), e.g. a till's compiled code
     * cache. The till's own data, files and settings are always removed.
     */
    'reset' => [
        'storage_folders' => [],

        /*
         * Tables a fresh start leaves as they are (`migrations` always stays). The Android till adds its device store
         * (`phone_settings`), which holds the activation.
         */
        'kept_tables' => ['migrations'],
    ],

    /*
     * The queue each kind of work goes on, and the workers the till starts and stops. The PC till runs a worker per
     * queue; a till with one worker (NativePHP Mobile runs only the default queue) maps every name to `default`.
     */
    'queues' => [
        'push' => 'push',
        'pull' => 'pull',
        'images' => 'images',
        'default' => 'default',
    ],

    /*
     * The business currency (ISO code). BDT (and a till in Bangla) groups amounts in lakh and crore (1,23,456.00), any
     * other currency western (123,456.00); Support\TillNumbers.
     */
    'currency' => env('SYLLOO_POS_CURRENCY', 'BDT'),

    /*
     * Where the till's calls go (decentralised tenant, regional-servers-plan.md D8; Support\BusinessAddress). Activation
     * goes to the portal's door `<portal_url>/device/v1/activate` (404 there: today's central ERP `erp.base_url`); after
     * it every call goes to the business's own `host_url` the office names. `portal_url` unset: the production portal
     * (https://sylloo.eu) when the till talks to the production ERP (https://sylloo.app), else none; empty: none.
     * In production the business address and socket must be https on one of `business_domains` (or a subdomain).
     */
    'addresses' => [
        'portal_url' => env('SYLLOO_PORTAL_URL'),
        'business_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('SYLLOO_BUSINESS_DOMAINS', 'sylloo.app,sylloo.dev,sylloo.eu'))))),
    ],
];
