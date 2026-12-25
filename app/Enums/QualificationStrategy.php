<?php

namespace App\Enums;

/**
 * The authoritative catalogue of strategies the Factory supports.
 *
 * This enumeration is the single source of truth: it is what the qualification
 * agent is shown, what a qualification response is validated against, and what
 * is persisted on a qualified request. Nothing else may define a strategy, and
 * the agent may never introduce one.
 *
 * Requirement decomposition is deliberately absent — breaking a large request
 * into several is not the Factory's responsibility.
 */
enum QualificationStrategy: string
{
    case ImplementFeature = 'ImplementFeature';

    case FixBug = 'FixBug';

    case ReviewPullRequest = 'ReviewPullRequest';

    case InvestigateError = 'InvestigateError';

    case RunTests = 'RunTests';

    case DeployApplication = 'DeployApplication';

    case DesignComponent = 'DesignComponent';

    case ImproveFactory = 'ImproveFactory';

    /**
     * What the strategy is for, where it stops, and what it produces.
     *
     * The boundary sentence matters as much as the purpose: most misselection
     * is between neighbouring strategies (investigate vs. fix, run vs. repair,
     * review vs. change, design vs. implement), so each description says what
     * the strategy is *not*.
     */
    public function description(): string
    {
        return match ($this) {
            self::ImplementFeature => 'Implement a bounded software feature or change in behaviour that is described clearly enough to begin planning. '
                .'Covers the whole implementation effort, including reading existing code, changing files, and running and repairing the tests that cover the change. '
                .'Does not cover reviewing someone else\'s proposed changes, or deploying the result. '
                .'Expected outcome: code changes.',

            self::FixBug => 'Correct an identified software defect: the request names a specific wrong behaviour, error or regression to be made right. '
                .'Covers diagnosing the identified defect and changing the code to resolve it, including verifying the fix. '
                .'Does not cover open-ended investigation where no change is wanted, nor adding new capability. '
                .'Expected outcome: a verified fix.',

            self::ReviewPullRequest => 'Evaluate proposed code changes that already exist and report findings on them. '
                .'Requires the changes to be identifiable, such as a pull request number or branch. '
                .'Does not cover modifying the code under review or merging it. '
                .'Expected outcome: review findings.',

            self::InvestigateError => 'Investigate an error, failure or unexpected behaviour to establish its cause, where the requested outcome is understanding rather than a change. '
                .'Covers reproducing, tracing and explaining the behaviour. '
                .'Does not cover changing the code to resolve it. '
                .'Expected outcome: an investigation report.',

            self::RunTests => 'Execute an existing test suite, or an identified part of one, and report what it produced. '
                .'Does not cover writing new tests or correcting the failures it reveals. '
                .'Expected outcome: test results.',

            self::DeployApplication => 'Perform a bounded deployment of an identified application version to an identified environment. '
                .'Requires both what is being deployed and where to be determined. '
                .'Does not cover building the change being deployed, nor designing release infrastructure. '
                .'Expected outcome: a deployment result.',

            self::DesignComponent => 'Produce a design for a software component: its responsibilities, interfaces, structure and trade-offs. '
                .'Does not cover implementing the design, and does not cover decomposing a product requirement into separate pieces of work. '
                .'Expected outcome: a technical specification.',

            self::ImproveFactory => 'Improve the Factory\'s own implementation — the application that performs this qualification. '
                .'Covers producing changes to the Factory\'s code. '
                .'Does not cover authorising, deploying or activating those changes in the running Factory. '
                .'Expected outcome: Factory code changes.',
        };
    }

    /**
     * The catalogue exactly as it is supplied to the qualification agent.
     */
    public static function catalogue(): string
    {
        return collect(self::cases())
            ->map(fn (self $strategy): string => sprintf('- %s: %s', $strategy->value, $strategy->description()))
            ->implode("\n");
    }

    /** @return array<int, string> */
    public static function identifiers(): array
    {
        return array_column(self::cases(), 'value');
    }
}
