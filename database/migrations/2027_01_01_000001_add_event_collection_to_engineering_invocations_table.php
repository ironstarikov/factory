<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of an invocation's native event stream was collected.
 *
 * Two columns beside the four outcomes and deliberately not one of them:
 * evidence that is incomplete says nothing about whether the work succeeded.
 * The evidence itself is not here. It is a journal on the Factory host, named
 * by the invocation's identifier, written while the invocation runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            // "collecting" from the moment collection begins, so an
            // invocation whose Factory process was interrupted still says
            // that a journal exists and was never closed. Null means
            // collection was never begun.
            $table->string('collection_state')->nullable();

            // Why it is incomplete, what was counted, and what is missing.
            $table->json('collection')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            $table->dropColumn(['collection_state', 'collection']);
        });
    }
};
