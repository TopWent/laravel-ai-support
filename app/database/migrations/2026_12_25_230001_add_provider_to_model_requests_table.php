<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_requests', function (Blueprint $table) {
            $table->string('provider')->nullable();
            $table->text('error')->nullable();
            $table->dropColumn(['cache_read_tokens', 'cache_write_tokens']);
        });

        DB::table('model_requests')->where('stop_reason', 'refusal')->update(['stop_reason' => 'content_filter']);
    }

    public function down(): void
    {
        Schema::table('model_requests', function (Blueprint $table) {
            $table->dropColumn(['provider', 'error']);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
        });
    }
};
