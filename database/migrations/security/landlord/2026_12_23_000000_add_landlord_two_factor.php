<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection(config('multitenancy-kit.landlord_database_connection_name'));
        $schema->table('users', function (Blueprint $table): void {
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
            $table->uuid('two_factor_reset_id')->nullable();
        });

        $schema->table('tenant_user_impersonation_tokens', function (Blueprint $table): void {
            $table->unsignedBigInteger('central_user_id')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection(config('multitenancy-kit.landlord_database_connection_name'));
        $schema->dropColumns('tenant_user_impersonation_tokens', 'central_user_id');
        $schema->dropColumns('users', ['app_authentication_secret', 'app_authentication_recovery_codes', 'two_factor_reset_id']);
    }
};
