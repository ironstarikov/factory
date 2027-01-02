<?php

namespace App\Enums;

/** What the administrator lets the Factory do with a requested feature. */
enum FeatureDelivery: string
{
    /** Recognised, qualified and given an environment. Nothing is executed in it. */
    case Disabled = 'disabled';

    /** An accepted commit in the Factory's own workspace is what is asked for. Nothing is published. */
    case Local = 'local';

    /** The accepted commit has to be in an open pull request as well. */
    case PullRequest = 'pull_request';
}
