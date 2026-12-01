<?php
// Access: signing in with a session code, and the sign-in token that follows.
//
// The club site's server sends a code (rochtain/isteach). If it works, the
// plugin makes a random TOKEN, keeps only its hash, and hands the token back
// once. The club site then sends the token with later requests (X-Dojo-Token)
// to say "this visitor is signed in to tonight's session". Signing out
// (rochtain/amach) deletes it. Routes are in rest-access.php.
//
// Two limits keep this safe:
//   - A token stops working at the end of the session day (the code's own end),
//     and also if it sits unused for TOKEN_IDLE_SECONDS.
//   - Failed sign-ins are counted, and once too many have failed recently, no
//     sign-in is tried at all until the count falls. It needs no IP address:
//     the count is per scope (live or test). The price is that someone who
//     deliberately fails often can stop sign-ins for a while; they can't get in.
//
// Nothing here records who signed in, or when a code was used.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// How long a token may sit unused before it stops working.
const TOKEN_IDLE_SECONDS = 3600;

// Failed sign-ins are counted in windows of this many seconds (15 minutes).
const ATTEMPT_WINDOW = 900;

// Sign-in is refused while the failures in this window and the one before it
// reach this number. So at most about 20 wrong guesses can be made per 15 to 30
// minutes, however the guesses are spread.
const ATTEMPT_LIMIT = 20;

// ---------------------------------------------------------------------------
// Counting failed sign-ins
// ---------------------------------------------------------------------------

// Which window a moment (a Unix time in seconds) falls in.
function attempts_bucket(int $now): int {
	return intdiv($now, ATTEMPT_WINDOW);
}

// The failures counted in this window and the one before it.
function attempts_recent(int $now): int {
	global $wpdb;
	$table = attempts_table();
	return (int) $wpdb->get_var(
		$wpdb->prepare("SELECT COALESCE(SUM(failures), 0) FROM {$table} WHERE bucket >= %d AND ", attempts_bucket($now) - 1) . scope_where()
	);
}

function attempts_locked(int $now): bool {
	return attempts_recent($now) >= ATTEMPT_LIMIT;
}

// Counts one failed sign-in. The unique key on (scope, bucket) makes this one
// atomic step: two failures at the same instant both get counted.
function attempts_record(int $now): void {
	global $wpdb;
	$table = attempts_table();
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table} (scope, bucket, failures) VALUES (%s, %d, 1) ON DUPLICATE KEY UPDATE failures = failures + 1",
			scope_require(),
			attempts_bucket($now)
		)
	);
}

// ---------------------------------------------------------------------------
// Tokens
// ---------------------------------------------------------------------------

// A token is random, so a plain SHA-256 hash is enough to store it by.
function token_hash(string $token): string {
	return hash('sha256', $token);
}

// The moment a token's idle limit falls, never later than the end of its day.
function token_idle_until(string $valid_until, int $now): string {
	$idle = utc_now($now + TOKEN_IDLE_SECONDS);
	return $idle < $valid_until ? $idle : $valid_until;
}

// Makes a token for an accepted code and returns it. Only its hash is saved.
function token_issue(array $code_row, int $now): string {
	global $wpdb;
	$token = bin2hex(random_bytes(32));
	$wpdb->insert(
		tokens_table(),
		[
			'scope' => scope_require(),
			'session_id' => (int) $code_row['session_id'],
			'kind' => $code_row['kind'],
			'token_hash' => token_hash($token),
			'valid_until' => $code_row['valid_until'],
			'idle_until' => token_idle_until($code_row['valid_until'], $now),
		],
		['%s', '%d', '%s', '%s', '%s', '%s']
	);
	return $token;
}

// Finds the token row for a token, but only if it still works: not past the
// end of its day, and not left idle too long. Checked on every use, so a token
// is refused even if the cleanup job hasn't removed it yet.
// A token that works is also moved forward: it is "used", so its idle limit restarts.
function token_find(string $token, int $now): ?array {
	global $wpdb;
	if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
		return null;
	}
	$table = tokens_table();
	$now_utc = utc_now($now);
	$row = $wpdb->get_row(
		$wpdb->prepare("SELECT * FROM {$table} WHERE token_hash = %s AND valid_until > %s AND idle_until > %s AND ", token_hash($token), $now_utc, $now_utc) . scope_where(),
		ARRAY_A
	);
	if (!is_array($row)) {
		return null;
	}
	$row['idle_until'] = token_idle_until($row['valid_until'], $now);
	$wpdb->update($table, ['idle_until' => $row['idle_until']], ['id' => (int) $row['id']], ['%s'], ['%d']);
	return $row;
}

// Signs a token out. Does nothing if it is already gone.
function token_revoke(string $token): void {
	global $wpdb;
	if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
		return;
	}
	$wpdb->delete(tokens_table(), ['token_hash' => token_hash($token), 'scope' => scope_require()], ['%s', '%s']);
}

// ---------------------------------------------------------------------------
// Signing in
// ---------------------------------------------------------------------------

// Tries a code. $now is a Unix time (for testing; normally the real time).
// Returns ['ok' => true, 'token' => ..., 'kind' => ..., 'session' => row]
// or ['ok' => false, 'status' => 401 or 429, 'error' => 'dojo_bad_code' or 'dojo_locked'].
// A wrong code, an expired code and a code for a cancelled session all give the
// same answer, so the reply never says which.
function signin(string $raw_code, ?int $now = null): array {
	$now ??= time();
	if (attempts_locked($now)) {
		return ['ok' => false, 'status' => 429, 'error' => 'dojo_locked'];
	}

	$code = code_normalise($raw_code);
	$row = $code === '' ? null : code_lookup($code, utc_now($now));
	$session = $row === null ? null : session_get((int) $row['session_id']);
	if ($row === null || $session === null || $session['status'] === 'cancelled') {
		attempts_record($now);
		return ['ok' => false, 'status' => 401, 'error' => 'dojo_bad_code'];
	}

	return ['ok' => true, 'token' => token_issue($row, $now), 'kind' => $row['kind'], 'session' => $session];
}
