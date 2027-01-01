<?php

namespace App\GitHub;

use RuntimeException;

/**
 * A GitHub interaction that could not produce authoritative metadata.
 *
 * Every message is written here, in full, by this application. Nothing a
 * subprocess printed and nothing derived from a credential is ever
 * interpolated into one: these messages are shown to an administrator, and a
 * failing "gh" command prints the token it was given often enough that
 * forwarding its output is not a risk worth taking.
 */
class GitHubException extends RuntimeException
{
    public static function invalidRepositoryName(): self
    {
        return new self(
            'The repository must be given as "owner/repository", using only letters, digits, dots, hyphens and underscores.'
        );
    }

    public static function missingCredentials(): self
    {
        return new self('No GitHub personal access token was supplied, so nothing was attempted.');
    }

    public static function cliMissing(): self
    {
        return new self('The GitHub CLI (gh) is not installed, or is not on the PATH of this process.');
    }

    public static function timedOut(int $seconds): self
    {
        return new self(sprintf('GitHub did not answer within %d seconds.', $seconds));
    }

    public static function invalidCredentials(string $repository): self
    {
        return new self(sprintf(
            'GitHub rejected the supplied token. Check that it is current and that it grants access to [%s].',
            $repository,
        ));
    }

    public static function forbidden(string $repository, string $permission = 'Metadata: Read'): self
    {
        return new self(sprintf(
            'The supplied token may not read [%s]. Grant it "%s" for that repository and try again.',
            $repository,
            $permission,
        ));
    }

    public static function notFound(string $repository): self
    {
        return new self(sprintf(
            'GitHub reports no repository [%s] reachable with the supplied token. Check the name, and that the token is scoped to this repository.',
            $repository,
        ));
    }

    public static function unavailable(string $repository): self
    {
        return new self(sprintf(
            'Repository metadata for [%s] could not be retrieved from GitHub.',
            $repository,
        ));
    }

    public static function malformedPullRequests(string $repository): self
    {
        return new self(sprintf(
            'GitHub returned something other than a pull request collection for [%s], so read access to its pull '
                .'requests was not established.',
            $repository,
        ));
    }

    public static function malformedMetadata(string $repository): self
    {
        return new self(sprintf(
            'GitHub returned metadata for [%s] that this Factory could not understand.',
            $repository,
        ));
    }

    public static function unreadableAnswer(string $repository): self
    {
        return new self(sprintf(
            'GitHub answered for [%s] with something that could not be read as what was asked for.', $repository,
        ));
    }
}
