<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * TEMPORARY single-row configuration for Partner Expenses testing.
 * Defaults are fail-closed: production approval and WhatsApp enabled.
 */
final class FinanceTestingSetting extends Model
{
    public const ENV_TESTING = 'TESTING';
    public const ENV_PRODUCTION = 'PRODUCTION';

    public const ENVIRONMENTS = [self::ENV_TESTING, self::ENV_PRODUCTION];

    protected $fillable = [
        'environment',
        'whatsapp_enabled',
    ];

    protected function casts(): array
    {
        return [
            'whatsapp_enabled' => 'boolean',
        ];
    }
}
