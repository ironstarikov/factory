<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one strategy execution a factory request may have, and its result.
 *
 * Five nullable columns on the request itself, and deliberately neither a
 * strategy execution table nor a stage table: a request is claimed for strategy
 * execution at most once, so there is never a second row to keep. What the
 * strategy did along the way is already recorded per engineering invocation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            // The execution attempt that claimed this request, and the token
            // every later write has to present. Never cleared, which is what
            // makes a second claim impossible. Never served over the API.
            $table->string('strategy_execution_id', 26)->nullable()->unique()->after('execution_failure');

            // When the strategy was claimed, and when its outcome was
            // recorded. Started and never finished is an interrupted execution
            // whose outcome nobody knows.
            $table->timestamp('strategy_started_at')->nullable()->after('strategy_execution_id');
            $table->timestamp('strategy_finished_at')->nullable()->after('strategy_started_at');

            // Elapsed time by a monotonic clock, because the timestamps have
            // one-second precision and follow the host's clock.
            $table->unsignedBigInteger('strategy_duration_ms')->nullable()->after('strategy_finished_at');

            // The structured result. Separate from `qualification_result` and
            // `execution_failure`: accepting the work, preparing somewhere to
            // do it and doing it are three different statements.
            $table->json('strategy_result')->nullable()->after('strategy_duration_ms');
        });
    }

    public function down(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->dropUnique(['strategy_execution_id']);
            $table->dropColumn([
                'strategy_execution_id',
                'strategy_started_at',
                'strategy_finished_at',
                'strategy_duration_ms',
                'strategy_result',
            ]);
        });
    }
};
