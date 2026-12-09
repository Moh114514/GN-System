<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table): void {
            $table->jsonb('permission_snapshot')->nullable();
        });
        Schema::table('settlement_runs', function (Blueprint $table): void {
            $table->jsonb('permission_snapshot')->nullable();
            $table->string('execution_source', 16)->default('legacy');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Task authorization provenance must be preserved. Restore a verified backup or deploy a forward fix.');
    }
};
