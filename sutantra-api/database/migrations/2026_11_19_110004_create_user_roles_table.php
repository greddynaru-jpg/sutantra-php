<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive dynamic roles. users.role remains the legacy account type used
     * by existing modules; this pivot holds additional application roles.
     */
    public function up(): void
    {
        if (! Schema::hasTable('user_roles')) {
            Schema::create('user_roles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'role_id']);
                $table->index('role_id');
            });
        }

        $roleIds = DB::table('roles')->pluck('id', 'code');

        DB::table('users')
            ->select('id', 'role')
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($roleIds): void {
                foreach ($users as $user) {
                    $roleId = $roleIds[$user->role] ?? null;

                    if ($roleId === null) {
                        continue;
                    }

                    DB::table('user_roles')->updateOrInsert(
                        ['user_id' => $user->id, 'role_id' => $roleId],
                        ['created_at' => now(), 'updated_at' => now()]
                    );
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_roles');
    }
};
