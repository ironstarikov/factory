<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            // How many administrative changes this registration has seen.
            //
            // It exists because repository verification takes minutes — a
            // clone, a push, a container build — and must not record a result
            // against a registration that an administrator changed while it
            // was running. A timestamp cannot answer that question: two
            // changes within the same second are indistinguishable at the
            // precision this schema stores, and "the row looks the same"
            // is not the same as "nothing happened to it".
            //
            // Every administrative write increments it in the same statement
            // that makes the change, and every administrative write is
            // conditional on the value it read. One counter, one column, no
            // lifecycle state machine and no lock table.
            $table->unsignedBigInteger('revision')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn('revision');
        });
    }
};
