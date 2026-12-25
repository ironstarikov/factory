<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            // Identifies the qualification attempt currently holding the
            // request. A conditional UPDATE on these two columns is what makes
            // claiming a request atomic: only one worker can win, the winner
            // may re-enter on its own retries, and a claim abandoned by a dead
            // worker becomes reclaimable once it is older than the lease.
            $table->string('qualification_claim_id', 26)->nullable()->after('qualification_result');
            $table->timestamp('qualification_started_at')->nullable()->after('qualification_claim_id');
        });
    }

    public function down(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->dropColumn(['qualification_claim_id', 'qualification_started_at']);
        });
    }
};
