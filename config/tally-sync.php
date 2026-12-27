<?php

return [
    // The ERP company the synced Tally company's records (such as suppliers)
    // belong to, by name, so only that company's users see them.
    'erp_company' => env('TALLY_SYNC_ERP_COMPANY', 'Reham Food KSA'),

    // Tally ledger groups whose ledgers (and those of their sub-groups) are
    // suppliers, and whether a group's suppliers are local or overseas.
    'supplier_ledger_groups' => [
        'Local Suppliers' => 'local',
        'Overseas Suppliers' => 'overseas',
    ],

    // Tally ledger groups that hold one ledger per employee, and what each
    // group's ledgers are. Linked to HR employees by
    // php artisan tally-sync:link-employees
    'employee_ledger_groups' => [
        'Employees' => 'loan',
        'Employees EOSB' => 'end_of_service',
        'Employees Payables' => 'payable',
        // "<name> Recovery": says whose sales the employee sees on their dashboard.
        'Cash Recovery' => 'salesman',
    ],
];
