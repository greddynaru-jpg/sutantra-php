<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Dynamic application roles. Existing users.role values are seeded as the
     * initial roles only; the legacy column itself is left untouched.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name', 150);
                $table->string('description', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_protected')->default(false);
                $table->timestamps();
            });
        }

        foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN, User::ROLE_USER] as $code) {
            DB::table('roles')->updateOrInsert(
                ['code' => $code],
                [
                    'name' => Str::headline(strtolower($code)),
                    'description' => 'Initial role migrated from the existing user account type.',
                    'is_active' => true,
                    'is_protected' => $code !== User::ROLE_USER,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
