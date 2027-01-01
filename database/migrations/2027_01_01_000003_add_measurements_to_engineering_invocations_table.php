<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How long each step of an invocation took the Factory.
 *
 * The lifecycle timestamps beside this resolve to one second, which is longer
 * than several of the steps between them. This is what the Factory measured
 * about itself and nothing about the engineering work: every metric of that is
 * derived from the evidence when it is asked for, and is stored nowhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            // Null means never measured, which is not zero: an invocation
            // from before this column, or one whose Factory was interrupted.
            $table->json('measurements')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            $table->dropColumn('measurements');
        });
    }
};
