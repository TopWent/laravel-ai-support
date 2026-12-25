<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->index()->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->string('status');
            $table->json('segments')->default('[]');
            $table->json('turns')->default('[]'); // jsonb reorders keys and breaks the prompt cache
            $table->timestampsTz();
        });

        DB::statement("CREATE UNIQUE INDEX one_reply_at_a_time ON messages (conversation_id) WHERE status = 'working'");
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
