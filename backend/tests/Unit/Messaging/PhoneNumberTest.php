<?php

namespace Tests\Unit\Messaging;

use App\Support\Phone\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** WAFFRLI (2026-12-05) — E.164 normalization with per-country rules. */
class PhoneNumberTest extends TestCase
{
    public static function cases(): array
    {
        return [
            ['938764750', null, '+963938764750'],
            ['0938764750', null, '+963938764750'],
            ['963938764750', null, '+963938764750'],
            ['+963 938 764 750', null, '+963938764750'],
            ['00963938764750', null, '+963938764750'],
            ['(0938) 764-750', null, '+963938764750'],
            ['٠٩٣٨٧٦٤٧٥٠', null, '+963938764750'],
            ['+963900000001', null, '+963900000001'],
            ['7911123456', '44', '+447911123456'],
            ['07911123456', '+44', '+447911123456'],
            ['93876475', null, null],          // a digit missing
            ['9387647501', null, null],        // a digit too many
            ['+963112345678', null, null],     // Syrian landline: not a mobile
            ['abc', null, null],
            ['', null, null],
            ['+0123456789', null, null],
        ];
    }

    #[DataProvider('cases')]
    public function test_normalize(string $input, ?string $country, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::normalize($input, $country));
    }

    public function test_country_code(): void
    {
        $this->assertSame('963', PhoneNumber::countryCode('963'));
        $this->assertSame('963', PhoneNumber::countryCode('+963'));
        $this->assertSame('963', PhoneNumber::countryCode('00963'));
        $this->assertNull(PhoneNumber::countryCode('xx'));
        $this->assertNull(PhoneNumber::countryCode('0'));
    }
}
