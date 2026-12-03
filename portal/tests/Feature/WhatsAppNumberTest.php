<?php

namespace Tests\Feature;

use App\Marketplace\WhatsAppNumber;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsAppNumberTest extends TestCase
{
    public static function acceptedNumbers(): array
    {
        return [
            'plain international' => ['+8801712345678', '8801712345678'],
            'without plus' => ['8801712345678', '8801712345678'],
            'double zero prefix' => ['008801712345678', '8801712345678'],
            'spaces and dashes' => ['+880 1712-345678', '8801712345678'],
            'parentheses' => ['(+880) 1712 345678', '8801712345678'],
            'dots' => ['880.1712.345678', '8801712345678'],
        ];
    }

    #[DataProvider('acceptedNumbers')]
    public function test_normalizes_valid_input(string $input, string $expected): void
    {
        $this->assertSame($expected, WhatsAppNumber::fromInput($input)?->digits);
    }

    public function test_keeps_leading_country_code_digits_intact(): void
    {
        // A number that legitimately starts with two zeros AFTER dialing prefix
        // handling must not be truncated by mistake.
        $this->assertSame('12025550123', WhatsAppNumber::fromInput('+1 202 555 0123')?->digits);
    }

    public static function rejectedNumbers(): array
    {
        return [
            'too short' => ['12345'],
            'letters' => ['+880abc45678'],
            'extension' => ['+8801712345678 ext 12'],
            'national trunk zero without country' => ['01712345678'],
            'too long' => ['1234567890123456'],
        ];
    }

    #[DataProvider('rejectedNumbers')]
    public function test_rejects_invalid_input(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        WhatsAppNumber::fromInput($input);
    }

    public function test_empty_input_is_null_not_an_error(): void
    {
        $this->assertNull(WhatsAppNumber::fromInput(null));
        $this->assertNull(WhatsAppNumber::fromInput(''));
        $this->assertNull(WhatsAppNumber::fromInput('   '));
    }

    public function test_try_from_input_never_throws(): void
    {
        $this->assertNull(WhatsAppNumber::tryFromInput('not a number'));
        $this->assertSame('8801712345678', WhatsAppNumber::tryFromInput('+880 1712 345678')?->digits);
    }

    public function test_display_and_wa_me_forms(): void
    {
        $number = WhatsAppNumber::fromInput('+8801712345678');

        $this->assertSame('+8801712345678', $number->display());
        $this->assertSame('https://wa.me/8801712345678', $number->waMe());
        $this->assertSame('8801712345678', (string) $number);
    }

    public function test_stored_value_is_read_tolerantly(): void
    {
        // A legacy value with punctuation must still resolve for display.
        $this->assertSame('8801712345678', WhatsAppNumber::stored('+880 1712-345678')?->digits);
        $this->assertNull(WhatsAppNumber::stored(null));
        $this->assertNull(WhatsAppNumber::stored(''));
    }
}
