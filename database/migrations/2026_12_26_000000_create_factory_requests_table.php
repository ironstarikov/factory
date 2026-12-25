<?php

use App\Enums\FactoryRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('factory_requests', function (Blueprint $table) {
            // Internal request ID. ULID: externally opaque, sortable by arrival.
            $table->ulid('id')->primary();

            // Optional caller-supplied submission ID. Unique database-wide; see
            // the ID namespace assumption documented in the README.
            $table->string('external_id')->nullable()->unique();

            // The original submission, stored verbatim and never mutated.
            $table->json('payload');

            // Canonical hash of the original payload, used to detect a repeat
            // submission that carries conflicting content under the same ID.
            $table->string('payload_hash', 64);

            // Qualification metadata, written alongside the immutable payload.
            $table->string('status')->default(FactoryRequestStatus::Received->value);
            $table->string('strategy')->nullable();
            $table->json('qualification_result')->nullable();

            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_requests');
    }
};
