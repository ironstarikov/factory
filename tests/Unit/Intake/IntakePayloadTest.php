<?php

namespace Tests\Unit\Intake;

use App\Intake\IntakePayload;
use App\Intake\MalformedEnvelopeException;
use JsonException;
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

    public function test_it_rejects_an_envelope_that_cannot_be_encoded_as_json(): void
    {
        try {
            IntakePayload::fromArray([
                'request' => 'Investigate the connection resets',
                'context' => ['error_log' => "\xB1\x31invalid utf-8"],
            ]);

            $this->fail('An unencodable envelope should have been rejected.');
        } catch (MalformedEnvelopeException $exception) {
            $this->assertStringContainsString(
                'must be encodable as JSON',
                $exception->errors['envelope'][0],
            );
        }
    }

    /**
     * json_encode() returns false for data it cannot represent, and casting
     * that to a string would hash the empty string — giving every unencodable
     * payload one shared hash and making unrelated requests look like repeats.
     */
    public function test_the_hash_throws_rather_than_hashing_an_unencodable_payload(): void
    {
        $this->expectException(JsonException::class);

        IntakePayload::hashOf(['request' => "\xB1\x31invalid utf-8"]);
    }

    public function test_the_hash_of_a_valid_payload_is_never_the_hash_of_nothing(): void
    {
        $this->assertNotSame(
            hash('sha256', ''),
            IntakePayload::hashOf(['request' => 'Fix the session expiration bug']),
        );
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
