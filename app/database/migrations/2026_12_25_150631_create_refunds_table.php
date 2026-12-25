<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('order_id')->index()->constrained();
            $table->foreignId('conversation_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->string('status');
            $table->string('reason');
            $table->unsignedInteger('amount_cents');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->string('provider_reference')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });

        DB::statement('ALTER TABLE refunds ADD CHECK (amount_cents > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
