<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\ConclusionRetrieval;
use App\OpenCode\InvocationConclusion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a final message has to contain for anything to be concluded from it. */
class ConclusionRetrievalTest extends TestCase
{
    #[DataProvider('readable')]
    public function test_one_delimited_object_is_read_and_the_rest_is_dropped(string $text): void
    {
        $conclusion = ConclusionRetrieval::parse($text, ['sk-secret'], 3);

        $this->assertSame(['verdict' => 'accepted'], $conclusion->content);
        $this->assertNull($conclusion->unavailable);
        $this->assertSame(3, $conclusion->commandsSucceeded);
    }

    public static function readable(): array
    {
        $json = '{"verdict": "accepted"}';

        return [
            'on its own' => ['<factory-conclusion>'.$json.'</factory-conclusion>'],
            'with prose around it' => ["I am done, sk-secret.\n<factory-conclusion>\n$json\n</factory-conclusion>\nThanks."],
            'in a code fence' => ["<factory-conclusion>\n```json\n$json\n```\n</factory-conclusion>"],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_anything_else_is_a_reason_and_not_a_conclusion(string $text, string $because): void
    {
        $conclusion = ConclusionRetrieval::parse($text, ['sk-secret/1']);

        $this->assertNull($conclusion->content);
        $this->assertSame($because, $conclusion->unavailable);
    }

    public static function unreadable(): array
    {
        $in = fn (string $json): string => '<factory-conclusion>'.$json.'</factory-conclusion>';

        return [
            'no report' => ['{"verdict": "accepted"}', InvocationConclusion::MISSING],
            'two reports' => [$in('{"verdict": "accepted"}').$in('{"verdict": "changes_required"}'), InvocationConclusion::AMBIGUOUS],
            'an unfinished report' => ['<factory-conclusion>{"verdict": "accepted"}', InvocationConclusion::MALFORMED],
            'markers the wrong way round' => ['</factory-conclusion>{}<factory-conclusion>', InvocationConclusion::MALFORMED],
            'not JSON' => [$in('accepted'), InvocationConclusion::MALFORMED],
            'a list' => [$in('["accepted"]'), InvocationConclusion::MALFORMED],
            'JSON with something after it' => [$in('{"verdict": "accepted"} or not'), InvocationConclusion::MALFORMED],
            'too much' => [$in('{"a": "'.str_repeat('x', ConclusionRetrieval::MAXIMUM_BYTES).'"}'), InvocationConclusion::TOO_LARGE],
            'a credential' => [$in('{"summary": "the key is sk-secret/1"}'), InvocationConclusion::WITHHELD],
            'an escaped credential' => [$in('{"summary": "the key is sk\u002dsecret\/1"}'), InvocationConclusion::WITHHELD],
        ];
    }

    public function test_what_a_model_wrote_is_not_dumped(): void
    {
        $this->assertStringNotContainsString('words', print_r(InvocationConclusion::reported(['summary' => 'words']), true));
    }
}
