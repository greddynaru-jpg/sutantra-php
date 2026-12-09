<?php

return [
    'master' => [
        'prefixes' => [
            'customer' => 'CUS',
            'employee' => 'EMP',
            'partner' => 'PTN',
        ],
        'length' => 6,
    ],

    'transactions' => [
        'prefixes' => [
            'order' => 'ORD-',
            'expense' => 'EXP-',
            'payment' => 'PAY-',
            'refund' => 'REF-',
            'partner_transaction' => 'PTR-',
            'partner_transaction_payment' => 'PTP-',
            'bulk_order_invoice' => 'BULKORD-',
        ],
        'timestamp_format' => 'ymdHis',
        'suffix_length' => 4,
        'timezone' => 'Asia/Kolkata',
        'generation_attempts' => 10,
    ],
];
