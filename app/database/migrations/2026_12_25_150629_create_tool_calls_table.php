<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->jsonb('input');
            $table->jsonb('output');
            $table->boolean('is_error');
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_calls');
    }
};
