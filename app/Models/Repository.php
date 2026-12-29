<?php

namespace App\Models;

use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A GitHub repository the Factory is authorised to work on.
 *
 * The registry holds exactly what the Factory needs to reach a repository: its
 * authoritative GitHub identity, the metadata GitHub itself reported, and the
 * credential to use for that one repository. Credentials belong to a
 * repository and to nothing else — there is no credential entity, no shared
 * token and no provider abstraction.
 *
 * A registered repository is not an enabled one. Registration proves that a
 * credential can read the repository's metadata; whether the repository can
 * actually be cloned, built and published to is established by repository
 * verification, which enables it.
 */
#[Fillable(['github_id', 'name', 'clone_url', 'default_branch', 'access_token', 'enabled', 'verified_at', 'verified_commit'])]
class Repository extends Model
{
    /** @use HasFactory<RepositoryFactory> */
    use HasFactory, HasUlids;

    /**
     * The credential never leaves the application through serialisation.
     *
     * This covers toArray(), toJson(), API responses, queue payloads that
     * carry a model, and anything that renders a model as data.
     */
    protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return [
            'github_id' => 'integer',
            'access_token' => 'encrypted',
            'enabled' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    /**
     * Whether a credential is stored, without decrypting it.
     *
     * Listing repositories asks this question, and listing has no business
     * holding a plaintext token in memory to answer it.
     */
    public function hasCredentials(): bool
    {
        return filled($this->getRawOriginal('access_token'));
    }

    /** Whether this repository has ever passed verification in full. */
    public function hasBeenVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /** The stored credential, decrypted, for use in a subprocess environment. */
    public function accessToken(): ?string
    {
        return $this->access_token;
    }
}
