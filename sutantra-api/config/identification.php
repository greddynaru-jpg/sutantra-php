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
        ],
        'timestamp_format' => 'ymdHis',
        'suffix_length' => 4,
        'timezone' => 'Asia/Kolkata',
        'generation_attempts' => 10,
    ],
];
