<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->index()->constrained()->cascadeOnDelete();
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
    }

    public function down(): void
    {
        Schema::dropIfExists('model_requests');
    }
};
