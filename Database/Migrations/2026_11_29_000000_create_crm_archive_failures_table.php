<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fehlgeschlagene Archivierungen je Thread und Zuordnung.
 *
 * Ohne diese Tabelle versucht der Cron einen gescheiterten Thread alle fünf
 * Minuten erneut — ohne Grenze und ohne dass jemand den Grund erfährt.
 */
class CreateCrmArchiveFailuresTable extends Migration
{
    public function up()
    {
        Schema::create('crm_archive_failures', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('thread_id');
            $table->unsignedInteger('crm_archive_id')->nullable();
            $table->integer('user_id')->nullable();

            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->dateTime('last_failed_at')->nullable();
            $table->dateTime('next_attempt_at')->nullable();
            $table->boolean('given_up')->default(false);

            $table->timestamps();

            $table->index(['thread_id', 'crm_archive_id']);
            $table->index(['given_up', 'next_attempt_at']);
            $table->index('conversation_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('crm_archive_failures');
    }
}
