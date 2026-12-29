<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            // When the repository last passed comprehensive verification in
            // full — including the cleanup of everything verification created.
            // Null for every repository registered before it was verified, and
            // for every repository that has never passed: a failed
            // verification never writes here, so a previous success is never
            // overwritten by a later failure.
            $table->timestamp('verified_at')->nullable();

            // The exact commit that verification actually acquired, published
            // and built. Verification establishes compatibility at one
            // revision; recording which one is what makes that claim checkable
            // afterwards.
            $table->string('verified_commit', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn(['verified_at', 'verified_commit']);
        });
    }
};
