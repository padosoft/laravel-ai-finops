<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.0 — running spend per budget scope and period. Incremented atomically when a
 * call is metered, read by the pre-flight budget check instead of a SUM over the
 * whole ledger on every AI call.
 */
return new class extends Migration
{
    private function table(): string
    {
        return config('ai-finops.storage.table_prefix', 'ai_finops_').'spend_counters';
    }

    private function connection(): ?string
    {
        return config('ai-finops.storage.connection');
    }

    public function up(): void
    {
        Schema::connection($this->connection())->create($this->table(), function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('scope_type', 32);
            // '' for the global scope: NULL would defeat the unique key below.
            $table->string('scope_id', 128)->default('');
            $table->string('period', 16);
            $table->dateTime('period_start');
            $table->decimal('amount', 20, 8)->default(0);
            $table->unsignedBigInteger('calls')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->unique(['scope_type', 'scope_id', 'period', 'period_start'], 'ai_finops_spend_counters_key');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection())->dropIfExists($this->table());
    }
};
