<?php

namespace Tests\Unit\Intake;

use App\Intake\IntakePayload;
use App\Intake\MalformedEnvelopeException;
use Tests\TestCase;

class IntakePayloadTest extends TestCase
{
    public function test_it_rejects_a_list_envelope(): void
    {
        $this->expectException(MalformedEnvelopeException::class);

        IntakePayload::fromArray(['Fix the bug']);
    }

    public function test_it_rejects_a_non_array_envelope(): void
    {
        $this->expectException(MalformedEnvelopeException::class);

        IntakePayload::fromArray('Fix the bug');
    }

    public function test_the_hash_is_insensitive_to_key_order(): void
    {
        $a = IntakePayload::fromArray([
            'request' => 'Do it',
            'context' => ['a' => 1, 'nested' => ['x' => 1, 'y' => 2]],
        ]);

        $b = IntakePayload::fromArray([
            'request' => 'Do it',
            'context' => ['nested' => ['y' => 2, 'x' => 1], 'a' => 1],
        ]);

        $this->assertSame($a->hash(), $b->hash());
    }

    public function test_the_hash_is_sensitive_to_content_and_list_order(): void
    {
        $base = IntakePayload::fromArray(['request' => 'Do it', 'context' => ['tags' => ['a', 'b']]]);

        $different = IntakePayload::fromArray(['request' => 'Do it', 'context' => ['tags' => ['b', 'a']]]);
        $this->assertNotSame($base->hash(), $different->hash());

        $otherRequest = IntakePayload::fromArray(['request' => 'Do something else', 'context' => ['tags' => ['a', 'b']]]);
        $this->assertNotSame($base->hash(), $otherRequest->hash());
    }

    public function test_the_external_id_is_not_part_of_the_content_hash(): void
    {
        $withId = IntakePayload::fromArray(['request' => 'Do it', 'external_id' => 'x']);
        $withoutId = IntakePayload::fromArray(['request' => 'Do it']);

        $this->assertSame($withId->hash(), $withoutId->hash());
        $this->assertSame(['request' => 'Do it'], $withId->originalPayload());
    }
}
