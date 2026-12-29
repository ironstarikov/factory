<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Repository targeting for factory requests.
 *
 * Both columns are nullable, and that nullability is a migration concern
 * rather than a contract: requests recorded before targeting became mandatory
 * keep their original payloads, hashes, identifiers and qualification
 * decisions exactly as they are, and no repository association is invented for
 * them. Every newly admitted request carries both, enforced by intake.
 *
 * The foreign key restricts deletion rather than cascading it: a historical
 * request records which repository it was submitted against, and losing that
 * association — or the request — because a registration was later removed
 * would rewrite history the Factory promises not to rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->foreignUlid('repository_id')
                ->nullable()
                ->after('submission_id')
                ->constrained('repositories')
                ->restrictOnDelete();

            // The effective Git reference, settled at admission: the submitted
            // reference, or the repository's default branch as it stood then.
            // Not a resolved commit — that belongs to workspace preparation.
            $table->string('target_ref')->nullable()->after('repository_id');
        });
    }

    public function down(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->dropForeign(['repository_id']);
            $table->dropColumn(['repository_id', 'target_ref']);
        });
    }
};
