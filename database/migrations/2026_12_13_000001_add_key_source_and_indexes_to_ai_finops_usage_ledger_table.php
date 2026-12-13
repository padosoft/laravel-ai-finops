<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.0 — who paid the provider (platform key vs the tenant's own key) and the
 * composite indexes the per-tenant reads need: every console/report query filters
 * by tenant (or user) AND a date range, which single-column indexes cannot serve.
 */
return new class extends Migration
{
    private function table(): string
    {
        return config('ai-finops.storage.table_prefix', 'ai_finops_').'usage_ledger';
    }

    private function connection(): ?string
    {
        return config('ai-finops.storage.connection');
    }

    public function up(): void
    {
        Schema::connection($this->connection())->table($this->table(), function (Blueprint $table): void {
            $table->string('key_source', 16)->nullable();

            $table->index(['tenant_id', 'created_at'], 'ai_finops_ledger_tenant_created_idx');
            $table->index(['tenant_id', 'purpose_tag', 'created_at'], 'ai_finops_ledger_tenant_purpose_created_idx');
            $table->index(['user_id', 'created_at'], 'ai_finops_ledger_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection())->table($this->table(), function (Blueprint $table): void {
            $table->dropIndex('ai_finops_ledger_tenant_created_idx');
            $table->dropIndex('ai_finops_ledger_tenant_purpose_created_idx');
            $table->dropIndex('ai_finops_ledger_user_created_idx');
            $table->dropColumn('key_source');
        });
    }
};
