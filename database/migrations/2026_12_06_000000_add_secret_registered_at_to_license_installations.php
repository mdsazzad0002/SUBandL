<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records when this install's signing secret was accepted by the provider.
 *
 * The secret is what lets the client tell the real provider's answer from a
 * forged one (see InstallSignature), so it may only ever travel to the
 * provider ONCE — on an install that has already registered it, a .env
 * pointed at a fake provider gets no secret and so cannot sign a
 * "license_valid" answer. This column is that "already registered" mark.
 *
 * Add-only and idempotent, like the other package migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('subandl.tables.installations', 'license_installations');

        if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'secret_registered_at')) {
            Schema::table($table, fn (Blueprint $t) => $t->timestamp('secret_registered_at')->nullable());
        }
    }

    public function down(): void
    {
        // Intentionally empty, like the base migration.
    }
};
