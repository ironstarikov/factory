<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How far an invocation's evidence could be reconciled with what the runtime
 * persisted.
 *
 * Beside the outcomes and not one of them, exactly like event collection. The
 * reconciled evidence itself is a file on the Factory host, named by the
 * invocation's identifier; what is here says whether there is one, what it
 * could not establish, and the digest that ties it to this row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            // "reconciling" from the moment native state is first read, so an
            // interrupted Factory leaves that behind. Null means it was never
            // begun, because no prompt may have reached a runtime.
            $table->string('reconciliation_state')->nullable();

            // Every reason, what was counted by where it came from, and the
            // digest of the evidence record.
            $table->json('reconciliation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('engineering_invocations', function (Blueprint $table) {
            $table->dropColumn(['reconciliation_state', 'reconciliation']);
        });
    }
};
