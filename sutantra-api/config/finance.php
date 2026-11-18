<?php

return [
    /*
     * Currency used for all finance presentation. Amounts remain decimal(14,2)
     * in the database and are never formatted in application logic.
     */
    'currency' => env('FINANCE_CURRENCY', 'INR'),

    /*
     * Initial profit split applied by FinanceSeeder to existing active partners.
     * Partner identities are never hardcoded here; the seeder reads partners
     * from the database in id order. The percentages are environment-driven so
     * a different ownership arrangement does not require a code change.
     */
    'initial_share_percentages' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('FINANCE_INITIAL_SHARE_PERCENTAGES', '50,50'))),
        static fn (string $value): bool => $value !== ''
    )),

    'initial_share_effective_from' => env('FINANCE_INITIAL_SHARE_EFFECTIVE_FROM', ''),
];
