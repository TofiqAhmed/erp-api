<?php

return [
    // When true, stock items arriving from Tally update the matching ERP
    // products straight away. Leave off until the dry run has been reviewed:
    // php artisan tally-sync:sync-products
    'sync_products' => (bool) env('TALLY_SYNC_PRODUCTS', false),
];
