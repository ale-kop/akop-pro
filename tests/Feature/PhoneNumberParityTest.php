<?php

namespace Tests\Feature;

use App\Support\WhatsApp\PhoneNumber;
use Tests\TestCase;

/**
 * `PhoneNumber` and its port in the direct-connection sidecar (direct-connection/src/phone.js)
 * answer the same fixtures. The sidecar decides which numbers a seller
 * excluded; Laravel decides which customer a number is. Disagreeing on what
 * "the same number" means would let an excluded chat in under its other
 * spelling, and nothing would notice.
 */
class PhoneNumberParityTest extends TestCase
{
    public function test_it_answers_the_fixtures_the_sidecar_answers(): void
    {
        $fixtures = json_decode(file_get_contents(base_path('direct-connection/test/fixtures/phone-numbers.json')), true);

        foreach ($fixtures['numbers'] as $case) {
            $this->assertSame($case['normalize'], PhoneNumber::normalize($case['input']), $case['input']);
            $this->assertSame($case['variants'], PhoneNumber::variants($case['input']), $case['input']);
        }

        foreach ($fixtures['pairs'] as $case) {
            $this->assertSame($case['matches'], PhoneNumber::matches($case['a'], $case['b']), "{$case['a']} ~ {$case['b']}");
        }
    }
}
