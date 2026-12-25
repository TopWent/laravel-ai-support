<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained();
            $table->unsignedInteger('quantity');
            $table->unique(['refund_id', 'order_item_id']);
        });

        DB::statement('ALTER TABLE refund_items ADD CHECK (quantity > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_items');
    }
};
