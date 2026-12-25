<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            // Internal identity of the submission that produced this request,
            // assigned by the queued intake job when it is constructed. It is
            // what makes queue redelivery idempotent for a submission whose
            // caller supplied no external ID: the unique index is the guard, so
            // a redelivered or concurrent copy of the same job collides here
            // instead of creating a second unit of work.
            //
            // Distinct from external_id: that one is the caller's own ID and is
            // deduplicated across transports, this one never leaves the
            // application and is null for every HTTP submission.
            $table->string('submission_id')->nullable()->unique()->after('external_id');
        });
    }

    public function down(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->dropColumn('submission_id');
        });
    }
};
