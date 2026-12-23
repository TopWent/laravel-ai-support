<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('customer');
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('number')->unique();
            $table->string('status');
            $table->string('tracking_number')->nullable();
            $table->text('customer_note')->nullable();
            $table->timestampTz('placed_at');
            $table->timestampTz('delivered_at')->nullable();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('sku');
            $table->string('name');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('unit_price_cents');
            $table->unique(['order_id', 'sku']);
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->text('instructions')->nullable();
            $table->json('tools')->nullable();
            $table->timestampTz('handed_off_at')->nullable();
            $table->text('hand_off_reason')->nullable();
            $table->timestampsTz();
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->string('status');
            $table->json('segments')->default('[]');
            $table->json('turns')->default('[]'); // jsonb reorders keys and breaks the prompt cache
            $table->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX one_reply_at_a_time ON messages (conversation_id) WHERE status = 'working'");

        Schema::create('tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->jsonb('input');
            $table->jsonb('output');
            $table->boolean('is_error');
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('model_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->string('model');
            $table->string('stop_reason');
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->unsignedInteger('cache_read_tokens');
            $table->unsignedInteger('cache_write_tokens');
            $table->unsignedBigInteger('cost_microusd');
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('created_at')->useCurrent()->index();
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status');
            $table->string('reason');
            $table->unsignedInteger('amount_cents');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->string('provider_reference')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });

        Schema::create('refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained();
            $table->unsignedInteger('quantity');
            $table->unique(['refund_id', 'order_item_id']);
        });

        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('action');
            $table->string('subject');
            $table->jsonb('data');
            $table->timestampTz('created_at')->useCurrent();
            $table->index('subject');
        });
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only', TG_TABLE_NAME;
            END $$;
            CREATE TRIGGER audit_log_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON audit_log
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_change();
            SQL);
    }
};
