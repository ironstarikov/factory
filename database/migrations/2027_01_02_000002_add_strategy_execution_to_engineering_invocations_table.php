<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which strategy execution an engineering invocation was admitted under.
 *
 * Null for an administrative one, and for everything recorded before
 * strategies could invoke anything. Written with the row and never changed: it
 * is what an execution's invocation allowance is counted from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            $table->string('strategy_execution_id', 26)->nullable()->after('factory_request_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            $table->dropIndex(['strategy_execution_id']);
            $table->dropColumn('strategy_execution_id');
        });
    }
};
