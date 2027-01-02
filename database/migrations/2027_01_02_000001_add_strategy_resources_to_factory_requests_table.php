<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a strategy execution was allowed to use, and what it used.
 *
 * Two columns because they are written at two moments. The policy is settled
 * with the claim, so that a configuration changed afterwards does not change
 * what an execution is recorded as having run under. The account is written
 * with the result, and summarises records kept per engineering invocation.
 * Neither is served over the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->json('strategy_constraints')->nullable()->after('strategy_started_at');
            $table->json('strategy_resources')->nullable()->after('strategy_result');
        });
    }

    public function down(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->dropColumn(['strategy_constraints', 'strategy_resources']);
        });
    }
};
