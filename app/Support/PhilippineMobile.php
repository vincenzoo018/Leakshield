<?php

namespace App\Support;

/**
 * Philippine mobile numbers. TrackNGo stores them in one form, 09XXXXXXXXX (what the forms and existing
 * records already use), and converts to 639XXXXXXXXX only when talking to the SMS gateway.
 *
 * A number is accepted only when its first four digits belong to a mobile network (NETWORK_PREFIXES) and it is not
 * obvious filler. That is as far as an offline check can go: it cannot tell whether the number is active or can
 * receive SMS; only a delivered message (or an OTP the owner types back) proves that.
 */
final class PhilippineMobile
{
    /**
     * 09xx prefixes assigned to Globe / TM / GOMO, Smart / TNT, Sun and DITO, combined from the published prefix lists
     * (Nov 2026). Mobile Number Portability lets a number change network but keeps its prefix, so the list only grows:
     * add a prefix here and in resources/js/lib/form-rules.ts when a network announces a new one.
     */
    public const NETWORK_PREFIXES = [
        // Globe / TM / GOMO
        '0904', '0905', '0906', '0915', '0916', '0917', '0926', '0927', '0935', '0936', '0937', '0945', '0953', '0954',
        '0955', '0956', '0962', '0965', '0966', '0967', '0975', '0976', '0977', '0978', '0979', '0995', '0996', '0997',
        // Smart / TNT
        '0907', '0908', '0909', '0910', '0911', '0912', '0913', '0914', '0918', '0919', '0920', '0921', '0928', '0929',
        '0930', '0938', '0939', '0940', '0946', '0947', '0948', '0949', '0950', '0951', '0961', '0963', '0968', '0969',
        '0970', '0981', '0989', '0998', '0999',
        // Sun (now Smart)
        '0922', '0923', '0924', '0925', '0931', '0932', '0933', '0934', '0941', '0942', '0943', '0944', '0973', '0974',
        // DITO
        '0991', '0992', '0993', '0994',
    ];

    /**
     * 09171234567, 9171234567, 639171234567 or +639171234567 (spaces, dashes, dots and brackets allowed)
     * become 09171234567; anything else returns null.
     */
    public static function normalize(?string $input): ?string
    {
        $local = self::format($input);

        return $local !== null && self::problem($local) === null ? $local : null;
    }

    /** The normalized number when the input is valid, otherwise the input unchanged (so validation reports it). */
    public static function normalizeInput(mixed $input): mixed
    {
        return is_string($input) ? (self::normalize($input) ?? $input) : $input;
    }

    public static function isValid(?string $input): bool
    {
        return self::normalize($input) !== null;
    }

    /** Why the number is refused (mirrors mobileNumberError in resources/js/lib/form-rules.ts), or null when it is valid. */
    public static function problem(?string $input): ?string
    {
        $local = self::format($input);

        if ($local === null) {
            return 'Enter an 11-digit mobile number starting with 09.';
        }
        if (!in_array(substr($local, 0, 4), self::NETWORK_PREFIXES, true)) {
            return 'This is not a real mobile number: ' . substr($local, 0, 4) . ' is not used by any Philippine network.';
        }
        if (self::isPlaceholder($local)) {
            return 'Enter a real mobile number, not a sample or filler number.';
        }

        return null;
    }

    /** 09171234567 -> 639171234567 (the gateway's format). */
    public static function toInternational(string $local): string
    {
        return '63' . substr($local, 1);
    }

    /** Any accepted spelling as 09XXXXXXXXX, before the network and filler checks */
    private static function format(?string $input): ?string
    {
        $digits = preg_replace('/[\s\-().]/', '', trim((string) $input));

        return preg_match('/^(?:\+?63|0)?(9\d{9})$/', $digits, $m) === 1 ? '0' . $m[1] : null;
    }

    /**
     * Obvious filler: the 9 digits after 09 all the same or 123456789 (09000000000, 09123456789), or the last 7 digits
     * one digit repeated or a straight run (09171234567, 09170000000, 09997654321).
     */
    private static function isPlaceholder(string $local): bool
    {
        $subscriber = substr($local, 2);
        $line = substr($local, 4);

        return count(array_unique(str_split($subscriber))) === 1
            || $subscriber === '123456789'
            || count(array_unique(str_split($line))) === 1
            || str_contains('0123456789', $line)
            || str_contains('9876543210', $line);
    }
}
