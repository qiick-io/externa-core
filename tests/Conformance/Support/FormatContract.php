<?php

declare(strict_types=1);

namespace Qiick\Standards\Conformance\Support;

/**
 * Wire-format contract of the fleet (convention F53): the shapes every product
 * emits and accepts for instants, language tags, time zones and phone numbers.
 *
 * Conformance C80–C83 run these predicates and fixtures against the product's
 * real API output and validation rules. Products may call them from their own
 * tests as well; the fixtures are the shared contract, so a product never keeps
 * a private list of "valid" zones or phones that drifts from the fleet's.
 *
 * Each predicate implements a named profile of the standard, not the whole of
 * it; the profile and what it leaves out are written on the method.
 */
final class FormatContract
{
    /**
     * Instants the fleet emits: RFC 3339 `date-time` in UTC.
     *
     * @var list<string>
     */
    public const VALID_INSTANTS = [
        '2026-12-12T09:30:00Z',
        '2026-12-12T09:30:00.123456Z',
        '2026-12-12T09:30:00+00:00',
        '2016-12-31T23:59:60Z',
        '2028-02-29T00:00:00Z',
    ];

    /**
     * @var list<string>
     */
    public const INVALID_INSTANTS = [
        '2026-12-12 09:30:00',
        '2026-12-12T09:30:00',
        '2026-12-12T09:30:00-00:00',
        '2026-12-12T10:30:00+01:00',
        '2026-12-12t09:30:00z',
        '2026-12-12T09:30Z',
        '2026-02-30T09:30:00Z',
        '2026-12-12T24:00:00Z',
        '1765531800',
        'Sat, 12 Dec 2026 09:30:00 GMT',
    ];

    /**
     * Language tags the fleet emits and offers: the language[-script][-region]
     * [-variant] profile of BCP 47, in canonical case.
     *
     * @var list<string>
     */
    public const VALID_LANGUAGE_TAGS = [
        'en',
        'it',
        'de',
        'en-GB',
        'pt-BR',
        'es-419',
        'zh-Hant-TW',
        'sr-Latn-RS',
        'de-CH-1996',
    ];

    /**
     * @var list<string>
     */
    public const INVALID_LANGUAGE_TAGS = [
        '',
        'en_US',
        'pt_BR',
        'EN',
        'en-us',
        'zh-hant-TW',
        'english',
        'e',
        'en-',
        'en--US',
        'en-US-',
        'de-CH-1996-1996',
        'i-klingon',
        'x-private',
        'en-a-bbb',
    ];

    /**
     * IANA tz database identifiers every product accepts. Backward-compatible
     * aliases (`US/Eastern`) are in neither list: a product may accept or refuse
     * them (`timezone:all_with_bc`), but stores what it accepted unchanged.
     *
     * @var list<string>
     */
    public const VALID_TIME_ZONES = [
        'UTC',
        'Europe/Rome',
        'Europe/Zurich',
        'America/New_York',
        'America/Argentina/Buenos_Aires',
        'America/St_Johns',
        'Asia/Kolkata',
        'Australia/Lord_Howe',
        'Pacific/Chatham',
    ];

    /**
     * Offsets, abbreviations, wrong case and unknown names are not zones: an
     * offset or `CEST` has no DST rules, so recurring schedules drift twice a year.
     * The empty string is left out here and below: whether a field is required is
     * the product's choice, not a format question.
     *
     * @var list<string>
     */
    public const INVALID_TIME_ZONES = [
        'Mars/Olympus_Mons',
        'europe/rome',
        'Europe/Rome ',
        'Europe/Atlantis',
        '+02:00',
        'UTC+2',
        'GMT+2',
        'CEST',
        'Central European Time',
        '../../etc/passwd',
    ];

    /**
     * Phone numbers in E.164: `+`, a country code that never starts with 0,
     * at most 15 digits in all, no spaces or punctuation.
     *
     * @var list<string>
     */
    public const VALID_PHONE_NUMBERS = [
        '+14155552671',
        '+393331234567',
        '+442071838750',
        '+41446681800',
        '+861012345678',
        '+123456789012345',
    ];

    /**
     * @var list<string>
     */
    public const INVALID_PHONE_NUMBERS = [
        '+',
        '14155552671',
        '00393331234567',
        '+0393331234567',
        '+1234567890123456',
        '+39 333 123 4567',
        '+39-333-1234567',
        '+1 (415) 555-2671',
        '3331234567',
        '+39333123456a',
        "+393331234567\n",
    ];

    /**
     * RFC 3339 §5.6 `date-time` with a UTC offset.
     *
     * Profile: `T` and `Z` upper case (the §5.6 note lets an application require
     * it); the offset is `Z` or `+00:00`, because the fleet writes instants in UTC
     * (F8); `-00:00` is refused, since §4.3 reserves it for an unknown local
     * offset. Fractional seconds are optional; second 60 is allowed for a leap
     * second (§5.7) but the date must exist (§5.7, `checkdate`).
     */
    public static function isRfc3339UtcInstant(string $value): bool
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d|60)(?:\.\d+)?(?:Z|\+00:00)$/D';

        if (preg_match($pattern, $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    /**
     * BCP 47 (RFC 5646 §2.1) well-formed `langtag`, restricted to
     * language[-script][-region]*(-variant), in the §2.1.1 canonical case
     * (language and variants lower, script title, region upper).
     *
     * Out of the profile, so refused: extended language subtags, extensions
     * (`-u-…`), private use (`x-…`) and grandfathered tags, none of which a
     * product offers. Registry validity (§2.2.9: is `zz` a language?) is not
     * checked; products offer a fixed list that the fixtures cover.
     */
    public static function isBcp47LanguageTag(string $value): bool
    {
        $pattern = '/^[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-(?:[A-Z]{2}|\d{3}))?((?:-(?:[0-9a-z]{5,8}|\d[0-9a-z]{3}))*)$/D';

        if (preg_match($pattern, $value, $matches) !== 1) {
            return false;
        }

        // RFC 5646 §2.2.5: a variant subtag appears at most once in a tag.
        $variants = array_filter(explode('-', $matches[1]));

        return count($variants) === count(array_unique($variants));
    }

    /**
     * A canonical identifier of the IANA tz database as PHP ships it. Exact
     * match: the database is case-sensitive. Backward-compatible aliases are
     * left to the product (see VALID_TIME_ZONES).
     */
    public static function isIanaTimeZone(string $value): bool
    {
        return in_array($value, \DateTimeZone::listIdentifiers(), true);
    }

    /**
     * ITU-T E.164 international number in its stored form: `+`, a country code
     * that starts with 1–9, and at most 15 digits in all (E.164 §6.1).
     *
     * Out of scope: whether the number is allocated (needs a numbering plan
     * library) and parsing local or formatted input, which a product does before
     * it stores the value.
     */
    public static function isE164PhoneNumber(string $value): bool
    {
        return preg_match('/^\+[1-9]\d{1,14}$/D', $value) === 1;
    }
}
