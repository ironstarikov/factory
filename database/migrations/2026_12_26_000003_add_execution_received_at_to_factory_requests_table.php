<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            // When the execution entry point received this qualified request.
            //
            // It records that the handover was consumed, not that the work was
            // performed: execution is not implemented, and the request stays
            // `qualified`. A single nullable timestamp is the whole mechanism —
            // there is no execution entity and no execution history table.
            //
            // Written at most once, by a conditional UPDATE that requires the
            // column to still be null, so a redelivered execution message
            // cannot overwrite the original receipt.
            $table->timestamp('execution_received_at')->nullable()->after('qualification_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('factory_requests', function (Blueprint $table) {
            $table->dropColumn('execution_received_at');
        });
    }
};
