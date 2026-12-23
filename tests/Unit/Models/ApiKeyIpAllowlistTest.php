<?php

declare(strict_types=1);

use App\Models\ApiKey;

/**
 * API key `ip_allowlist` matching: IPv4, IPv6 and IPv4-mapped clients through IpUtils.
 *
 * Semantics under test: empty allowlist allows every address; a malformed entry never matches
 * (fail closed); IPv4 single/CIDR behaviour stays identical; an IPv4-mapped IPv6 address
 * (`::ffff:x.x.x.x`) on either side matches its IPv4 form.
 */
dataset('ipv4 allowlist matches', [
    'single address' => ['203.0.113.10', ['203.0.113.10'], true],
    'single address miss' => ['203.0.113.11', ['203.0.113.10'], false],
    'cidr hit' => ['203.0.113.50', ['203.0.113.0/24'], true],
    'cidr miss' => ['198.51.100.50', ['203.0.113.0/24'], false],
    'cidr /32' => ['203.0.113.10', ['203.0.113.10/32'], true],
]);

it('keeps ipv4 single and cidr matching unchanged', function (string $clientIp, array $allowlist, bool $isAllowed): void {
    $apiKey = new ApiKey(['ip_allowlist' => $allowlist]);

    expect($apiKey->allowsIp($clientIp))->toBe($isAllowed);
})->with('ipv4 allowlist matches');

it('matches an ipv6 client against a single address and a cidr', function (string $clientIp, array $allowlist, bool $isAllowed): void {
    $apiKey = new ApiKey(['ip_allowlist' => $allowlist]);

    expect($apiKey->allowsIp($clientIp))->toBe($isAllowed);
})->with([
    'single hit' => ['2001:db8::1', ['2001:db8::1'], true],
    'single miss' => ['2001:db8::2', ['2001:db8::1'], false],
    'cidr hit' => ['2001:db8:abcd::1', ['2001:db8::/32'], true],
    'cidr miss' => ['2001:db9::1', ['2001:db8::/32'], false],
]);

it('matches an ipv4-mapped ipv6 client against an ipv4 allowlist entry', function (string $clientIp, array $allowlist): void {
    $apiKey = new ApiKey(['ip_allowlist' => $allowlist]);

    expect($apiKey->allowsIp($clientIp))->toBeTrue();
})->with([
    'mapped against single' => ['::ffff:203.0.113.5', ['203.0.113.5']],
    'mapped against cidr' => ['::ffff:203.0.113.5', ['203.0.113.0/24']],
]);

it('treats an ipv4-mapped allowlist entry as its ipv4 address for an ipv4 client', function (string $clientIp, array $allowlist, bool $isAllowed): void {
    $apiKey = new ApiKey(['ip_allowlist' => $allowlist]);

    expect($apiKey->allowsIp($clientIp))->toBe($isAllowed);
})->with([
    'mapped single, ipv4 client' => ['203.0.113.5', ['::ffff:203.0.113.5'], true],
    'mapped single in hex, ipv4 client' => ['203.0.113.5', ['::ffff:cb00:7105'], true],
    'mapped /120, ipv4 client inside' => ['203.0.113.77', ['::ffff:203.0.113.0/120'], true],
    'mapped /120, ipv4 client outside' => ['198.51.100.7', ['::ffff:203.0.113.0/120'], false],
    'mapped single, other ipv4 client' => ['203.0.113.6', ['::ffff:203.0.113.5'], false],
    'mapped single, mapped client' => ['::ffff:203.0.113.5', ['::ffff:203.0.113.5'], true],
    'mapped hex client, ipv4 entry' => ['0:0:0:0:0:ffff:cb00:7105', ['203.0.113.5'], true],
    // The whole mapped block must not become IPv4 /0 and open the key to every native IPv4 client.
    'mapped /96, ipv4 client' => ['203.0.113.5', ['::ffff:0:0/96'], false],
    'mapped /96, mapped client keeps its raw match' => ['::ffff:203.0.113.5', ['::ffff:0:0/96'], true],
    'mapped /97, ipv4 client in that half' => ['10.0.0.1', ['::ffff:0:0/97'], true],
    'mapped /97, ipv4 client in the other half' => ['203.0.113.5', ['::ffff:0:0/97'], false],
    // A mapped CIDR shorter than /96 is not an IPv4 range: it is not widened to one.
    'mapped /80, ipv4 client' => ['203.0.113.5', ['::ffff:0:0/80'], false],
    // IPv4-compatible (::a.b.c.d) and other IPv6 forms are not unwrapped.
    'ipv4-compatible entry, ipv4 client' => ['203.0.113.5', ['::203.0.113.5'], false],
    'ipv6 range, mapped client keeps its raw match' => ['::ffff:203.0.113.5', ['::/0'], true],
    'mapped client, unrelated ipv6 entry' => ['::ffff:203.0.113.5', ['2001:db8::/32'], false],
]);

it('never matches a malformed allowlist entry (fail closed)', function (array $allowlist): void {
    $apiKey = new ApiKey(['ip_allowlist' => $allowlist]);

    expect($apiKey->allowsIp('203.0.113.5'))->toBeFalse()
        ->and($apiKey->allowsIp('2001:db8::1'))->toBeFalse();
})->with([
    'garbage string' => [['not-a-cidr']],
    'mask not numeric' => [['203.0.113.0/abc']],
    'ipv4 mask out of range' => [['203.0.113.0/33']],
    'ipv6 mask out of range' => [['2001:db8::/129']],
]);

it('allows every address when the allowlist is empty or null', function (?array $allowlist): void {
    $apiKey = new ApiKey(['ip_allowlist' => $allowlist]);

    expect($apiKey->allowsIp('203.0.113.5'))->toBeTrue()
        ->and($apiKey->allowsIp('2001:db8::1'))->toBeTrue();
})->with([
    'null' => [null],
    'empty array' => [[]],
]);

it('allows no address when the stored allowlist does not hold a list', function (string $stored): void {
    $apiKey = (new ApiKey)->setRawAttributes(['ip_allowlist' => $stored]);

    expect($apiKey->allowsIp('203.0.113.5'))->toBeFalse()
        ->and($apiKey->allowsIp('2001:db8::1'))->toBeFalse();
})->with([
    'truncated json' => ['["203.0.113.5"'],
    'empty text' => [''],
    'json null' => ['null'],
    'empty object' => ['{}'],
    'number' => ['5'],
    'string' => ['"203.0.113.5"'],
    'cidr string' => ['"0.0.0.0/0"'],
]);

it('still matches the entries of an allowlist stored with keys', function (): void {
    $apiKey = (new ApiKey)->setRawAttributes(['ip_allowlist' => '{"1":"203.0.113.0/24"}']);

    expect($apiKey->allowsIp('203.0.113.5'))->toBeTrue()
        ->and($apiKey->allowsIp('198.51.100.7'))->toBeFalse();
});

it('accepts only well-formed allowlist entries for validation', function (string $entry, bool $isValid): void {
    expect(ApiKey::isValidAllowlistEntry($entry))->toBe($isValid);
})->with([
    'ipv4' => ['203.0.113.10', true],
    'ipv4 cidr' => ['203.0.113.0/24', true],
    'ipv6' => ['2001:db8::1', true],
    'ipv6 cidr' => ['2001:db8::/32', true],
    'garbage' => ['not-a-cidr', false],
    'bad mask' => ['203.0.113.0/33', false],
    'empty' => ['', false],
]);
