<?php

namespace Tests\Unit\Intake;

use App\Intake\IntakePayload;
use App\Intake\MalformedEnvelopeException;
use JsonException;
use Tests\TestCase;

class IntakePayloadTest extends TestCase
{
    /** A syntactically valid repository ID; whether it is registered is intake's question, not the envelope's. */
    private const REPOSITORY = '01MAZS6N2DV7AYRV7DTE7RMKFW';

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
                'repository_id' => self::REPOSITORY,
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
            'repository_id' => self::REPOSITORY,
            'request' => 'Do it',
            'context' => ['a' => 1, 'nested' => ['x' => 1, 'y' => 2]],
        ]);

        $b = IntakePayload::fromArray([
            'repository_id' => self::REPOSITORY,
            'request' => 'Do it',
            'context' => ['nested' => ['y' => 2, 'x' => 1], 'a' => 1],
        ]);

        $this->assertSame($a->hash(), $b->hash());
    }

    public function test_the_hash_is_sensitive_to_content_and_list_order(): void
    {
        $base = $this->payload(['context' => ['tags' => ['a', 'b']]]);

        $different = $this->payload(['context' => ['tags' => ['b', 'a']]]);
        $this->assertNotSame($base->hash(), $different->hash());

        $otherRequest = $this->payload(['request' => 'Do something else', 'context' => ['tags' => ['a', 'b']]]);
        $this->assertNotSame($base->hash(), $otherRequest->hash());
    }

    public function test_the_external_id_is_not_part_of_the_content_hash(): void
    {
        $withId = $this->payload(['external_id' => 'x']);
        $withoutId = $this->payload();

        $this->assertSame($withId->hash(), $withoutId->hash());
        $this->assertSame(
            ['repository_id' => self::REPOSITORY, 'request' => 'Do it'],
            $withId->originalPayload(),
        );
    }

    public function test_the_submitted_target_is_part_of_the_original_payload(): void
    {
        $payload = $this->payload(['ref' => 'release/2.1']);

        $this->assertSame(self::REPOSITORY, $payload->repositoryId);
        $this->assertSame('release/2.1', $payload->ref);
        $this->assertSame([
            'repository_id' => self::REPOSITORY,
            'ref' => 'release/2.1',
            'request' => 'Do it',
        ], $payload->originalPayload());
    }

    public function test_the_hash_distinguishes_repositories_and_references(): void
    {
        $base = $this->payload();

        $this->assertNotSame(
            $base->hash(),
            $this->payload(['repository_id' => '01MAZS6N2DV7AYRV7DTE7RMKFX'])->hash(),
        );

        $this->assertNotSame($base->hash(), $this->payload(['ref' => 'main'])->hash());

        $this->assertNotSame(
            $this->payload(['ref' => 'main'])->hash(),
            $this->payload(['ref' => 'develop'])->hash(),
        );
    }

    /**
     * An omitted reference and an explicit null are the same submission, as an
     * omitted and a null context already are.
     */
    public function test_an_omitted_reference_hashes_as_a_null_one(): void
    {
        $this->assertSame($this->payload()->hash(), $this->payload(['ref' => null])->hash());
        $this->assertSame($this->payload()->originalPayload(), $this->payload(['ref' => null])->originalPayload());
    }

    /** @param array<string, mixed> $envelope */
    private function payload(array $envelope = []): IntakePayload
    {
        return IntakePayload::fromArray($envelope + [
            'repository_id' => self::REPOSITORY,
            'request' => 'Do it',
        ]);
    }
}
