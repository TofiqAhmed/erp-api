<?php

return [
    // When true, stock items arriving from Tally update the matching ERP
    // products straight away. Leave off until the dry run has been reviewed:
    // php artisan tally-sync:sync-products
    'sync_products' => (bool) env('TALLY_SYNC_PRODUCTS', false),

    // Tally ledger groups that hold one ledger per employee, and what each
    // group's ledgers are. Linked to HR employees by
    // php artisan tally-sync:link-employees
    'employee_ledger_groups' => [
        'Employees' => 'loan',
        'Employees EOSB' => 'end_of_service',
        'Employees Payables' => 'payable',
    ],
];
