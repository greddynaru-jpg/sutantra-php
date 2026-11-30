<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Only actions that actually exist in the application are seeded here.
     * Administrators may add more records later; enforcement is explicit.
     */
    private const CODES = [
        'designations.view',
        'designations.create',
        'designations.update',
        'designations.activate',
        'roles.view',
        'roles.create',
        'roles.update',
        'roles.activate',
        'roles.assign_permissions',
        'permissions.view',
        'permissions.create',
        'permissions.update',
        'permissions.activate',
        'users.view_roles',
        'users.assign_roles',
        'employees.view',
        'employees.create',
        'employees.update',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            Schema::create('permissions', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 100)->unique();
                $table->string('name', 150);
                $table->string('module', 50);
                $table->string('description', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        foreach (self::CODES as $code) {
            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                [
                    'name' => Str::headline(str_replace(['.', '_'], ' ', $code)),
                    'module' => Str::before($code, '.'),
                    'description' => 'Initial permission for an existing application action.',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('permissions');
    }
};
