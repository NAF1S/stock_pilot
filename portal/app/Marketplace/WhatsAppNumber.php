<?php

namespace App\Marketplace;

use InvalidArgumentException;

/**
 * A business WhatsApp number, normalized once so every entry point (setup,
 * registration, settings, selling profile, imports) produces the same value.
 *
 * Storage form is the digits-only `wa.me` form: country code included, no "+"
 * and no leading zeros. Formatting for display is a separate concern.
 */
final class WhatsAppNumber
{
    /** E.164 allows 8..15 digits including the country code. */
    private const MIN_DIGITS = 8;

    private const MAX_DIGITS = 15;

    private function __construct(public readonly string $digits) {}

    /**
     * Normalize user input, or return null for an empty value.
     *
     * Accepts "+880 1712-345678", "00 880 1712 345678", "(880) 1712 345678".
     * Rejects letters, extensions ("x123"), short codes and overlong input.
     *
     * @throws InvalidArgumentException
     */
    public static function fromInput(?string $input): ?self
    {
        if ($input === null) {
            return null;
        }

        $trimmed = trim($input);

        if ($trimmed === '') {
            return null;
        }

        // An extension is ambiguous for a business line: reject rather than guess.
        if (preg_match('/\b(ext|x|#)\s*\d+/i', $trimmed)) {
            throw new InvalidArgumentException('Remove the extension from the WhatsApp number.');
        }

        // Anything that is not a digit or ordinary human punctuation means this is
        // not a phone number. Silently stripping letters would happily turn
        // "+880abc45678" into a number that dials someone else.
        if (preg_match('/[^\d\s+().\-\/]/u', $trimmed)) {
            throw new InvalidArgumentException('Enter the number using digits, spaces, + and dashes only.');
        }

        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        // 00-prefixed international dialing.
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        // A single leading 0 is a national trunk prefix; without a country code
        // we cannot know which one. Reject instead of inventing a country.
        if (str_starts_with($digits, '0')) {
            throw new InvalidArgumentException('Include the country code, for example +8801712345678.');
        }

        if (strlen($digits) < self::MIN_DIGITS || strlen($digits) > self::MAX_DIGITS) {
            throw new InvalidArgumentException('Enter a full international WhatsApp number with country code.');
        }

        return new self($digits);
    }

    /** Best-effort normalization for read paths that must never throw. */
    public static function tryFromInput(?string $input): ?self
    {
        try {
            return self::fromInput($input);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function stored(?string $stored): ?self
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $stored) ?? '';

        return $digits === '' ? null : new self($digits);
    }

    public function display(): string
    {
        return '+'.$this->digits;
    }

    public function waMe(): string
    {
        return 'https://wa.me/'.$this->digits;
    }

    public function equals(self $other): bool
    {
        return $this->digits === $other->digits;
    }

    public function __toString(): string
    {
        return $this->digits;
    }
}
