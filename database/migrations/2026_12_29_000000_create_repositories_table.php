<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repositories', function (Blueprint $table) {
            // Internal repository ID. ULID: externally opaque, sortable by
            // registration order, and stable across GitHub renames.
            $table->ulid('id')->primary();

            // GitHub's own numeric repository ID. This is the authoritative
            // external identity: it survives a rename or a transfer, which the
            // owner/repository name does not. Unique in the database so two
            // concurrent registrations of the same repository cannot both win.
            $table->unsignedBigInteger('github_id')->unique();

            // Canonical "owner/repository" name, as GitHub reports it. Not
            // unique: a renamed repository keeps its github_id, and a name
            // freed by a rename may legitimately be taken by another record.
            $table->string('name');

            // Canonical HTTPS clone URL, as GitHub reports it. Credentials are
            // never embedded here; they are supplied per subprocess.
            $table->string('clone_url');

            $table->string('default_branch');

            // GitHub personal access token, encrypted by Laravel's "encrypted"
            // cast with the application key. The ciphertext is a base64 JSON
            // envelope several times the length of the token, so TEXT rather
            // than a bounded string column. Nullable so that "are credentials
            // configured" is a real question the registry can answer.
            $table->text('access_token')->nullable();

            // Registration never enables a repository. Enabling follows
            // repository compatibility verification, which is a later
            // milestone.
            $table->boolean('enabled')->default(false);

            $table->timestamps();

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repositories');
    }
};
