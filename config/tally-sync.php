<?php

return [
    // Tally ledger groups that hold one ledger per employee, and what each
    // group's ledgers are. Linked to HR employees by
    // php artisan tally-sync:link-employees
    'employee_ledger_groups' => [
        'Employees' => 'loan',
        'Employees EOSB' => 'end_of_service',
        'Employees Payables' => 'payable',
    ],
];
