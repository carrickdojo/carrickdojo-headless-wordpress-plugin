<?php
// The club's basic settings: name, day and time, venue, contact details,
// capacity and the mentor-to-ninja ratio.
//
// Why settings exist: other dojos meet on other days, at other times and
// places, so none of this is fixed in the code. The rest of the plugin reads
// these values through settings_get(). The admin screen that edits them is in
// admin.php.
//
// All the settings are saved together as ONE WordPress option (one row in the
// database), called "dojo_club_settings".

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

const SETTINGS_OPTION = 'dojo_club_settings';

// The days of the week we accept, as written in the saved settings.
const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

// The value used for any setting nobody has set yet.
// Times are left empty on purpose: we don't know a club's times, so none is invented.
function settings_defaults(): array {
	return [
		'club_name' => 'My Dojo',
		'weekday' => 'tuesday',
		'start_time' => '', // "HH:MM", 24 hour clock, in the club's timezone. Empty means not set.
		'end_time' => '',
		'venue_name' => '',
		'venue_address' => '',
		'contact_email' => '',
		'contact_phone' => '',
		'capacity' => 50, // The most ninjas allowed in a session.
		'ratio' => 13, // The most ninjas allowed per mentor.
		'timezone' => 'Europe/Dublin',
	];
}

// Returns every setting, filling any missing one from the defaults.
// The saved values are cleaned again on the way out, so a hand-edited
// database row can never hand the rest of the plugin a bad value.
function settings_get(): array {
	$saved = get_option(SETTINGS_OPTION, []);
	if (!is_array($saved)) {
		$saved = [];
	}
	return settings_sanitize($saved);
}

// Returns one setting by name (for example settings_value('capacity')).
function settings_value(string $key): mixed {
	return settings_get()[$key] ?? null;
}

// Cleans up a set of settings. Anything missing or invalid becomes the default.
// $raw is the untrusted input (the form, or the saved row). Returns a full,
// clean set of settings.
function settings_sanitize(array $raw): array {
	$defaults = settings_defaults();
	$clean = [];

	// Plain text, short. sanitize_text_field strips tags and line breaks.
	$clean['club_name'] = limit_text(sanitize_text_field((string) ($raw['club_name'] ?? '')), 80);
	if ($clean['club_name'] === '') {
		$clean['club_name'] = $defaults['club_name'];
	}

	// The weekday must be one of the seven names.
	$weekday = strtolower((string) ($raw['weekday'] ?? ''));
	$clean['weekday'] = in_array($weekday, WEEKDAYS, true) ? $weekday : $defaults['weekday'];

	// A time is "HH:MM" such as 18:30 or 09:05. The pattern means: two digits
	// 00-23, a colon, two digits 00-59. Anything else (or empty) means "not set".
	foreach (['start_time', 'end_time'] as $key) {
		$time = trim((string) ($raw[$key] ?? ''));
		$clean[$key] = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1 ? $time : '';
	}

	$clean['venue_name'] = limit_text(sanitize_text_field((string) ($raw['venue_name'] ?? '')), 120);
	// The address may run over several lines, so line breaks are kept.
	$clean['venue_address'] = limit_text(sanitize_textarea_field((string) ($raw['venue_address'] ?? '')), 300);

	// sanitize_email returns an empty string for anything that isn't an email.
	$clean['contact_email'] = limit_text(sanitize_email((string) ($raw['contact_email'] ?? '')), 120);

	// A phone number: keep only digits, spaces, +, ( ), and - (for example "+353 71 123 4567").
	$phone = preg_replace('/[^0-9 +()\-]/', '', (string) ($raw['contact_phone'] ?? ''));
	$clean['contact_phone'] = limit_text(trim((string) $phone), 30);

	// Whole numbers within sensible limits. Out of range or not a number: default.
	$clean['capacity'] = clamp_int($raw['capacity'] ?? null, 1, 500, $defaults['capacity']);
	$clean['ratio'] = clamp_int($raw['ratio'] ?? null, 1, 50, $defaults['ratio']);

	// The timezone must be a real one (for example "Europe/Dublin").
	$timezone = (string) ($raw['timezone'] ?? '');
	$clean['timezone'] = in_array($timezone, timezone_identifiers_list(), true) ? $timezone : $defaults['timezone'];

	return $clean;
}

// Cuts text to at most $max characters (counting letters, not bytes, so an
// accented letter such as "é" counts as one).
function limit_text(string $text, int $max): string {
	return mb_substr($text, 0, $max);
}

// Turns a value into a whole number between $min and $max.
// If it isn't a whole number, or is outside the limits, returns $fallback.
function clamp_int(mixed $value, int $min, int $max, int $fallback): int {
	if (is_int($value)) {
		$number = $value;
	} elseif (is_string($value) && preg_match('/^\d{1,6}$/', trim($value)) === 1) {
		$number = (int) trim($value);
	} else {
		return $fallback;
	}
	return ($number >= $min && $number <= $max) ? $number : $fallback;
}
