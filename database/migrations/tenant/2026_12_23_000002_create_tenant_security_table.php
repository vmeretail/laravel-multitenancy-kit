<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): string
    {
        return config('multitenancy-kit.tenant_database_connection_name');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('tenant_security', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('require_two_factor')->default(false);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('tenant_security');
    }
};
