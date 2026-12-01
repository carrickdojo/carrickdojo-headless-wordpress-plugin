<?php
// TOTP: the six-digit codes that an authenticator app shows and changes every
// 30 seconds. This file holds only the arithmetic. It stores nothing and
// needs no other plugin or library. Where the secret is kept, and who is
// allowed to sign in, are decided in second-step.php.
//
// How it works, in plain words: the site and the person's app share one secret
// (random bytes). Both work out the current "step" (the number of whole 30
// second periods since 1 January 1970), scramble the step with the secret
// (HMAC-SHA1, the standard method in RFC 6238) and keep six digits of the
// result. If both get the same six digits, the person holds the secret.
//
// Testing: RFC 6238 (appendix B) publishes an example secret, times and the
// codes they must give. This file was checked against those published codes.
//
// 32-bit warning: the host runs a 32-bit PHP. Whole numbers stop at about 2
// billion there, and pack() formats "J", "P", "q" and "Q" don't exist. Keep to
// 32-bit-safe code in this file.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The settings every authenticator app expects by default. Changing them
// would break apps, so they are fixed here.
const TOTP_PERIOD = 30; // Seconds a code lasts.
const TOTP_DIGITS = 6; // Digits in a code.
const TOTP_DRIFT = 1; // Steps either side of "now" that are accepted (clock drift).
const TOTP_SECRET_BYTES = 20; // 160 bits: what RFC 4226 recommends.

// The letters Base32 uses. Apps show and accept the secret written this way
// (letters A to Z and digits 2 to 7) because it is easy to read and type.
const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

// A new random secret, as raw bytes. random_bytes is PHP's secure generator.
function totp_secret_new(): string {
	return random_bytes(TOTP_SECRET_BYTES);
}

// Raw bytes to Base32 text, with no "=" padding (apps don't need it).
// Example: the bytes "Hi" become "JBUQ".
function base32_encode(string $raw): string {
	$bits = '';
	foreach (str_split($raw) as $char) {
		$bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
	}
	$out = '';
	foreach (str_split($bits, 5) as $chunk) {
		// The last chunk may be short: fill it with zeros up to 5 bits.
		$chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
		$out .= BASE32_ALPHABET[bindec($chunk)];
	}
	return $out;
}

// Base32 text back to raw bytes. Spaces and "=" are ignored and capitals
// don't matter. Returns null if the text holds anything else.
function base32_decode(string $text): ?string {
	$text = strtoupper(str_replace([' ', '=', '-'], '', $text));
	$bits = '';
	foreach (str_split($text) as $char) {
		$value = strpos(BASE32_ALPHABET, $char);
		if ($value === false) {
			return null;
		}
		$bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
	}
	$raw = '';
	// Whole bytes only: leftover bits at the end are padding and are dropped.
	foreach (str_split($bits, 8) as $byte) {
		if (strlen($byte) === 8) {
			$raw .= chr((int) bindec($byte));
		}
	}
	return $raw;
}

// The current step number: whole 30 second periods since 1 January 1970.
function totp_step(?int $now = null): int {
	return intdiv($now ?? time(), TOTP_PERIOD);
}

// The code for one step. $raw_secret is the secret as raw bytes.
function totp_code(string $raw_secret, int $step): string {
	// The step as 8 bytes, most significant first. It is written as two 32-bit
	// halves ("N2"), NOT with the 64-bit format "J": the club's host runs a
	// 32-bit PHP, where 64-bit formats are an error. The top half is always 0,
	// because a step is under 2 billion for thousands of years (the step is the
	// time in seconds divided by 30).
	$hash = hash_hmac('sha1', pack('N2', 0, $step), $raw_secret, true);
	// "Dynamic truncation" (RFC 4226): the last 4 bits of the hash say where
	// to take 4 bytes from. The top bit is cleared so the number is never negative.
	$offset = ord($hash[19]) & 0x0f;
	$number = unpack('N', substr($hash, $offset, 4));
	$value = ((int) $number[1]) & 0x7fffffff;
	return str_pad((string) ($value % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

// Checks a code the person typed against "now" and one step either side.
// Returns null if no step matches, or ['step' => the matching step,
// 'drift' => -1, 0 or 1]. A drift other than 0 means the person's device clock
// is about 30 seconds off from this site's clock.
// Every step is always checked (no early stop) and compared with hash_equals,
// so the time taken does not hint at which digits were right.
function totp_match(string $raw_secret, string $typed, ?int $now = null): ?array {
	$current = totp_step($now);
	$found = null;
	for ($drift = -TOTP_DRIFT; $drift <= TOTP_DRIFT; $drift++) {
		$expected = totp_code($raw_secret, $current + $drift);
		if (hash_equals($expected, $typed)) {
			$found = ['step' => $current + $drift, 'drift' => $drift];
		}
	}
	return $found;
}

// The "otpauth://" address that authenticator apps understand. Opening it (or
// pasting it into an app that accepts it) adds the account with no typing.
// The label is "Issuer:account"; both are URL-encoded so odd characters are safe.
function totp_uri(string $raw_secret, string $account, string $issuer): string {
	$label = rawurlencode($issuer) . ':' . rawurlencode($account);
	$query = http_build_query(
		[
			'secret' => base32_encode($raw_secret),
			'issuer' => $issuer,
			'algorithm' => 'SHA1',
			'digits' => TOTP_DIGITS,
			'period' => TOTP_PERIOD,
		],
		'',
		'&',
		PHP_QUERY_RFC3986
	);
	return 'otpauth://totp/' . $label . '?' . $query;
}
