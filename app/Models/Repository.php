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

    /**
     * A new registration starts at revision 1.
     *
     * Declared here as well as in the schema so that a freshly created model
     * carries the value in memory: every administrative write is conditional
     * on the revision it read, and reading null would make the first one fail.
     */
    protected $attributes = ['revision' => 1];

    protected function casts(): array
    {
        return [
            'github_id' => 'integer',
            'access_token' => 'encrypted',
            'enabled' => 'boolean',
            'verified_at' => 'datetime',
            'revision' => 'integer',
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

    /**
     * Apply one administrative change, unless the registration has moved.
     *
     * The registry's only concurrency control, and deliberately the smallest
     * one that answers the question it has to answer: has anything
     * administrative happened to this repository since the value I read?
     *
     * Every administrative write goes through here — a replaced credential, a
     * disabling, a recorded verification, and any future change to a
     * repository's identity or source metadata — and each one is a single
     * conditional UPDATE that both makes the change and increments the
     * revision. A caller that read revision 7 writes "where revision = 7, set
     * ..., revision = 8"; two concurrent callers therefore cannot both win,
     * and neither can silently overwrite the other's decision.
     *
     * The revision moves even when the attributes do not. Disabling an
     * already-disabled repository changes no column, and must still invalidate
     * a verification that is at that moment preparing to enable it.
     *
     * Attributes are set on the model first, so casts apply: an encrypted
     * credential reaches the database as ciphertext, not as a plain string a
     * query builder would have written verbatim.
     *
     * @param  array<string, mixed>  $attributes  What to change, if anything.
     * @param  int|null  $revision  The revision the caller read; the model's own when omitted.
     * @param  array<string, mixed>  $guard  Extra columns that must still hold their captured values.
     * @return bool Whether the change was applied. False means someone else got there first.
     */
    public function applyAdministrativeChange(array $attributes, ?int $revision = null, array $guard = []): bool
    {
        $revision ??= (int) $this->revision;

        $this->forceFill($attributes);

        // The dirty attributes, which is what the casts have already turned
        // into storable values.
        $values = $this->getDirty();

        $applied = static::query()
            ->whereKey($this->getKey())
            ->where('revision', $revision)
            ->where($guard)
            ->update([...$values, 'revision' => $revision + 1]) === 1;

        // Either way the in-memory model is made to agree with the database
        // rather than with what was attempted.
        $this->discardChanges();
        $this->refresh();

        return $applied;
    }

    /** Whether this repository has ever passed verification in full. */
    public function hasBeenVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /**
     * Whether the Factory may currently admit new work against this repository.
     *
     * Three persisted facts, and deliberately no fourth: enabled by a
     * sysadmin, verified at least once, and holding a credential. It asks
     * nothing of GitHub, decrypts nothing, and says nothing about whether the
     * repository can be reached right now — that is established by actually
     * preparing a workspace, which is where a current failure belongs.
     *
     * Verification is a point-in-time statement, and this treats it as one: a
     * past success is what it looks for, not a recent one and not one covering
     * the repository's latest commit.
     */
    public function isAvailableForWork(): bool
    {
        return (bool) $this->enabled && $this->hasBeenVerified() && $this->hasCredentials();
    }

    /** The stored credential, decrypted, for use in a subprocess environment. */
    public function accessToken(): ?string
    {
        return $this->access_token;
    }
}
