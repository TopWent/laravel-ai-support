<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');

        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->text('body');
            $table->boolean('published')->default(true);
            $table->timestampsTz();
        });

        Schema::create('article_ingestions', function (Blueprint $table) {
            $table->foreignId('article_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('indexed_version')->default(0);
            // With whole seconds now() can round up into the future, and the worker skips the row.
            $table->timestampTz('available_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('locked_until', 6)->nullable();
            $table->text('last_error')->nullable();
        });

        DB::unprepared(<<<'SQL'
            CREATE TABLE article_chunks (
                id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                article_id bigint NOT NULL REFERENCES articles ON DELETE CASCADE,
                position   int NOT NULL,
                heading    text NOT NULL,
                content    text NOT NULL,
                embedding  vector(384) NOT NULL,
                UNIQUE (article_id, position)
            );

            CREATE OR REPLACE FUNCTION queue_article_ingestion() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO article_ingestions AS i (article_id) VALUES (NEW.id)
                ON CONFLICT (article_id) DO UPDATE
                    SET version = i.version + 1, available_at = now(), last_error = NULL;
                NOTIFY article_ingestions;
                RETURN NULL;
            END $$;
            CREATE TRIGGER article_created AFTER INSERT ON articles
                FOR EACH ROW EXECUTE FUNCTION queue_article_ingestion();
            CREATE TRIGGER article_changed AFTER UPDATE ON articles
                FOR EACH ROW WHEN ((OLD.title, OLD.body) IS DISTINCT FROM (NEW.title, NEW.body))
                EXECUTE FUNCTION queue_article_ingestion();
            SQL);
    }
};
