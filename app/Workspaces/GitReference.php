<?php

namespace App\Workspaces;

/**
 * What this Factory accepts as a Git reference, syntactically.
 *
 * One rule, in one place. The Workspace Manager validates the reference it is
 * about to look up, and request intake validates the reference a caller
 * submitted long before any clone exists; both must agree, or a request would
 * be admitted carrying a target the Workspace Manager will later refuse.
 *
 * This is deliberately narrower than what Git accepts. The value is
 * user-supplied, and the two things that must never happen are it being read
 * as a command-line option and it being read as a revision expression, so a
 * leading hyphen and every character Git's revision syntax gives meaning
 * to — "~", "^", ":", "@{", "*", "?" and whitespace among them — are simply
 * not in the alphabet.
 *
 * It says nothing about whether the reference exists. Existence is a question
 * for a clone, and answering it is the Workspace Manager's job.
 */
final class GitReference
{
    public const MAX_LENGTH = 255;

    /** The one sentence that explains the rule, shared by everything that reports a breach of it. */
    public const REQUIREMENT = 'References may contain letters, digits, dots, hyphens, underscores and slashes, '
        .'and must begin with a letter or a digit; revision expressions are not accepted.';

    /** Whether a string is a branch name, tag name or full commit ID this Factory will look up. */
    public static function isValid(string $reference): bool
    {
        return $reference !== ''
            && mb_strlen($reference) <= self::MAX_LENGTH
            && preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#', $reference) === 1
            && ! str_contains($reference, '..')
            && ! str_contains($reference, '//')
            && ! str_ends_with($reference, '/')
            && ! str_ends_with($reference, '.')
            && ! str_ends_with($reference, '.lock');
    }
}
