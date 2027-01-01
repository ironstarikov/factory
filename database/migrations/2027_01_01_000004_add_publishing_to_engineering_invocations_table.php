<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an invocation was authorised to publish, and what was published.
 *
 * Two columns because they are two facts. The first is a decision the Factory
 * made before anything happened; the second is what GitHub said afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            $table->boolean('publishing')->default(false);

            // Null on an authorised invocation means nobody ever looked, which
            // is what an interrupted Factory leaves behind.
            $table->json('publication')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            $table->dropColumn(['publishing', 'publication']);
        });
    }
};
