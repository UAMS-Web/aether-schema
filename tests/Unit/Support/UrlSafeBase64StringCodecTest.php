<?php

declare(strict_types=1);

// cspell:ignore Glvbi

use Statamic\Fields\Value;
use UAMSWeb\Aether\Schema\Support\UrlSafeBase64StringCodec;

/**
 * Behavior of UrlSafeBase64StringCodec (src/Support/UrlSafeBase64StringCodec.php):
 * URL-safe Base64 without padding (`-`/`_` for `+`/`/`), a strict decode that throws on
 * invalid input, and plainStringFromAntlersValue (unwrap a Value, stringify scalars,
 * empty for unsupported types). Used by the base64_encode / base64_decode modifiers.
 *
 * @command  vendor/bin/pest tests/Unit/Support/UrlSafeBase64StringCodecTest.php
 */
it('encodes to a URL-safe token without padding', function (string $plain, string $expected): void {
    expect(UrlSafeBase64StringCodec::encode($plain))->toBe($expected);
})->with([
    'a taxonomy-style path' => ['section-name/page-title', 'c2VjdGlvbi1uYW1lL3BhZ2UtdGl0bGU'],
    'empty string encodes to empty' => ['', ''],
    'uses the URL-safe alphabet and strips padding' => ["\xfb\xff", '-_8'],
]);

it('round-trips encode then decode', function (string $original): void {
    expect(UrlSafeBase64StringCodec::decode(UrlSafeBase64StringCodec::encode($original)))->toBe($original);
})->with([
    'utf-8 text with a non-ASCII letter' => ['section-name/page-title café'],
    'a plain path' => ['section-name/page-title'],
    'empty string' => [''],
    'bytes needing url-safe replacement' => ["\xfb\xff"],
]);

it('decodes a known token back to the original', function (): void {
    expect(UrlSafeBase64StringCodec::decode('c2VjdGlvbi1uYW1lL3BhZ2UtdGl0bGU'))
        ->toBe('section-name/page-title');
});

it('decodes a token of every length without padding', function (string $token, string $expected): void {
    expect(UrlSafeBase64StringCodec::decode($token))->toBe($expected);
})->with([
    'length a multiple of four, needing no padding' => ['YWJj', 'abc'],
    'two characters short of a multiple of four' => ['YWJjZA', 'abcd'],
    'one character short of a multiple of four' => ['YWJjZGU', 'abcde'],
    'empty token' => ['', ''],
]);

it('throws on a token one character past a multiple of four', function (): void {
    expect(fn (): string => UrlSafeBase64StringCodec::decode('YWJjZ'))
        ->toThrow(InvalidArgumentException::class);
});

it('throws on a payload that is not valid Base64', function (): void {
    expect(fn (): string => UrlSafeBase64StringCodec::decode('@@@'))
        ->toThrow(InvalidArgumentException::class);
});

it('coerces an Antlers value to a plain string', function (mixed $value, string $expected): void {
    expect(UrlSafeBase64StringCodec::plainStringFromAntlersValue($value))->toBe($expected);
})->with([
    'a wrapped Value unwraps to its inner string' => [new Value('a/b'), 'a/b'],
    'an integer stringifies' => [42, '42'],
    'a bool true stringifies to "1"' => [true, '1'],
    'a plain string passes through' => ['hello', 'hello'],
    'null becomes empty' => [null, ''],
    'a wrapped Value holding null becomes empty' => [new Value(null), ''],
    'false becomes empty' => [false, ''],
    'an array becomes empty' => [['x'], ''],
    'a non-stringable object becomes empty' => [new stdClass, ''],
]);
