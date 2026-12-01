<?php
// Session codes: the short codes printed for a session night.
//
//   member   COLOUR-ANIMAL, for example RED-FOX      (a ninja or visitor)
//   mentor   four words, for example MAPLE-RIVER-LANTERN-ORBIT
//   screen   four words, for the projector or a shared screen
//
// A code belongs to one session and works on that session's day only (midnight
// to midnight in the club's timezone). The code itself is NEVER stored: only a
// keyed hash of it, so a person who reads the database can't read the codes.
// The plain codes exist only in the response that makes them, to be printed
// once. Nothing records who holds a code or when it was used.
//
// Signing in with a code is in access.php. Old codes are removed by cleanup.php.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The most codes one request may make, per kind.
const CODE_MAX = ['member' => 200, 'mentor' => 20, 'screen' => 10];

// The current time in UTC, written the way the database holds datetimes.
function utc_now(?int $now = null): string {
	return gmdate('Y-m-d H:i:s', $now ?? time());
}

// Tidies a code someone typed so it can be compared: capitals, with a single
// hyphen between words. Spaces, underscores and dots count as hyphens. Anything
// else (digits, accents, symbols) makes the code invalid, and "" is returned.
function code_normalise(string $text): string {
	$text = strtoupper(trim($text));
	if (strlen($text) > 60) {
		return '';
	}
	$text = preg_replace('/[\s_.]+/', '-', $text) ?? '';
	$text = trim(preg_replace('/-+/', '-', $text) ?? '', '-');
	return preg_match('/^[A-Z]+(-[A-Z]+){0,3}$/', $text) === 1 ? $text : '';
}

// The keyed hash a code is stored and looked up by. "Keyed" means the site's own
// secret salt (from wp-config.php) is mixed in, so the hash can't be worked out
// from the database alone. The scope is mixed in too.
function code_hash(string $scope, string $normalised): string {
	return hash_hmac('sha256', $scope . '|' . $normalised, wp_salt('auth'));
}

// When codes for a session date work, as two UTC datetimes: the start of that
// day in the club's timezone, and the start of the next day.
// Returns [valid_from, valid_until].
function code_window(string $date): array {
	$zone = new \DateTimeZone((string) settings_value('timezone'));
	$start = new \DateTimeImmutable($date . ' 00:00:00', $zone);
	$end = $start->modify('+1 day');
	$utc = new \DateTimeZone('UTC');
	return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s')];
}

// Makes one new random code of a kind, using PHP's secure random numbers.
function code_make_plain(string $kind): string {
	if ($kind === 'member') {
		return CODE_COLOURS[random_int(0, count(CODE_COLOURS) - 1)] . '-' . CODE_ANIMALS[random_int(0, count(CODE_ANIMALS) - 1)];
	}
	// Four different words.
	$words = [];
	while (count($words) < 4) {
		$word = CODE_WORDS[random_int(0, count(CODE_WORDS) - 1)];
		if (!in_array($word, $words, true)) {
			$words[] = $word;
		}
	}
	return implode('-', $words);
}

// How many codes a session has, by kind, for example ['member' => 50, 'screen' => 1].
function codes_counts(int $session_id): array {
	global $wpdb;
	$table = codes_table();
	$rows = $wpdb->get_results(
		$wpdb->prepare("SELECT kind, COUNT(*) AS total FROM {$table} WHERE session_id = %d AND ", $session_id) . scope_where() . ' GROUP BY kind',
		ARRAY_A
	);
	$counts = [];
	foreach (is_array($rows) ? $rows : [] as $row) {
		$counts[$row['kind']] = (int) $row['total'];
	}
	return $counts;
}

// Makes codes for a session. $counts is ['member' => 50, 'mentor' => 4, 'screen' => 1]
// (a missing or zero kind is skipped; each kind is capped by CODE_MAX).
// Codes that already exist stay valid: this adds more.
// Returns ['ok' => true, 'codes' => ['member' => ['RED-FOX', ...], ...], 'session' => row]
// with the PLAIN codes, which the caller must show once and never save, or errors.
function codes_generate(int $session_id, array $counts): array {
	global $wpdb;
	$session = session_get($session_id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	// Only for a session that is still on, today or later.
	if (!in_array($session['status'], ['planned', 'changed'], true) || $session['session_on'] < club_today()) {
		return ['ok' => false, 'errors' => ['codes_session']];
	}

	$wanted = [];
	foreach (CODE_KINDS as $kind) {
		$n = max(0, min(CODE_MAX[$kind], (int) ($counts[$kind] ?? 0)));
		if ($n > 0) {
			$wanted[$kind] = $n;
		}
	}
	if ($wanted === []) {
		return ['ok' => false, 'errors' => ['codes_none']];
	}

	[$from, $until] = code_window($session['session_on']);
	$table = codes_table();
	$scope = scope_require();
	$made = [];

	foreach ($wanted as $kind => $n) {
		$made[$kind] = [];
		$tries = 0;
		while (count($made[$kind]) < $n) {
			// A code can collide with one already made. The unique key refuses it,
			// and we simply try another. The limit stops a loop that can never end.
			if (++$tries > $n * 20 + 50) {
				return ['ok' => false, 'errors' => ['db']];
			}
			$plain = code_make_plain($kind);
			$added = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (scope, session_id, kind, code_hash, valid_from, valid_until) VALUES (%s, %d, %s, %s, %s, %s)",
					$scope,
					$session_id,
					$kind,
					code_hash($scope, $plain),
					$from,
					$until
				)
			);
			if ($added === false) {
				return ['ok' => false, 'errors' => ['db']];
			}
			if ($added === 1) {
				$made[$kind][] = $plain;
			}
		}
	}

	// The log says how many, never the codes.
	$summary = implode(', ', array_map(static fn(string $kind, array $list): string => count($list) . ' ' . $kind, array_keys($made), $made));
	audit_log('codes_created', 'Session codes were made.', 'scope ' . $scope . ', session ' . $session['session_on'] . ', ' . $summary);
	return ['ok' => true, 'codes' => $made, 'session' => $session];
}

// Deletes every code of a session, and any sign-in tokens made from them, so
// they stop working at once. Returns how many codes were deleted.
function codes_delete(int $session_id): int {
	global $wpdb;
	$scope = scope_require();
	$deleted = (int) $wpdb->delete(codes_table(), ['session_id' => $session_id, 'scope' => $scope], ['%d', '%s']);
	$wpdb->delete(tokens_table(), ['session_id' => $session_id, 'scope' => $scope], ['%d', '%s']);
	if ($deleted > 0) {
		audit_log('codes_deleted', 'The codes of a session were deleted.', 'scope ' . $scope . ', codes ' . $deleted);
	}
	return $deleted;
}

// Finds the code row for a tidied code, but only if it works right now.
// "Works right now" is checked here, on every read: an expired code is refused
// even if the cleanup job hasn't removed it yet.
function code_lookup(string $normalised, ?string $now_utc = null): ?array {
	global $wpdb;
	$table = codes_table();
	$now_utc ??= utc_now();
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT * FROM {$table} WHERE code_hash = %s AND valid_from <= %s AND valid_until > %s AND ",
			code_hash(scope_require(), $normalised),
			$now_utc,
			$now_utc
		) . scope_where() . ' LIMIT 1',
		ARRAY_A
	);
	return is_array($row) ? $row : null;
}
