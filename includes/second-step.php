<?php
// The second step of signing in to wp-admin: after the password, a six-digit
// code from an authenticator app (TOTP, see totp.php), or one recovery code.
//
// This file holds the RULES and the stored state: where the secret is kept,
// recovery codes, the lock after wrong codes, and the set-up, turn-off and
// reset steps. The login form hooks are in second-step-login.php and the
// screens are in admin-second-step.php.
//
// What is stored, per person, in WordPress user meta (no new table):
//   dojo_totp_secret    the secret, ENCRYPTED. Present only while the second step is on.
//   dojo_totp_pending   a new secret during set-up, encrypted, until the first code is confirmed.
//   dojo_totp_last      the last code step accepted, so a code can't be used twice.
//   dojo_totp_lock      the count of wrong codes and when the pause ends.
//   dojo_totp_recovery  the recovery codes, as hashes. A used code is removed.
//   dojo_totp_notice    set when a recovery code signed the person in, shown once.
//
// Why the secret is encrypted and not hashed: the site has to read it back to
// work out the code. The key comes from the WordPress "salts" in wp-config.php,
// which are NOT in the database. So someone who only reads the database learns
// nothing. The price: if the salts are changed, every secret becomes
// unreadable. Recovery codes are hashed on their own (no salt), so they still
// work then, and a person can sign in with one and set up again.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The roles that are asked to have a second step. For now the plugin only
// WARNS when one of these has none; it does not force it.
const SECOND_STEP_ROLES = ['dojo_safeguarding_officer', 'dojo_champion', 'dojo_webmaster', 'dojo_technical_mentor'];

// The user meta names (see the list at the top).
const META_SECRET = 'dojo_totp_secret';
const META_PENDING = 'dojo_totp_pending';
const META_LAST = 'dojo_totp_last';
const META_LOCK = 'dojo_totp_lock';
const META_RECOVERY = 'dojo_totp_recovery';
const META_NOTICE = 'dojo_totp_notice';
const SECOND_STEP_META = [META_SECRET, META_PENDING, META_LAST, META_LOCK, META_RECOVERY, META_NOTICE];

// Recovery codes: 8 of them, 12 letters and digits each, written as XXXX-XXXX-XXXX.
// The alphabet leaves out 0, O, 1, I and L, which are easy to mix up when
// reading a printed list. 31 symbols over 12 places is about 59 bits: far too
// many to guess, even with no limit.
const RECOVERY_COUNT = 8;
const RECOVERY_LENGTH = 12;
const RECOVERY_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

// The lock: 5 wrong codes pause app codes for 15 minutes. Recovery codes still work.
const SECOND_STEP_FAILS = 5;
const SECOND_STEP_LOCK_SECONDS = 900;

// ---------------------------------------------------------------------------
// Encrypting the secret
// ---------------------------------------------------------------------------

// The encryption key for one person: 32 bytes made from the site's salt and
// the person's user number. Mixing in the number means an encrypted secret
// copied onto another account would not open.
function second_step_key(int $user_id): string {
	return hash_hmac('sha256', 'dojo-club-second-step:' . $user_id, wp_salt('auth'), true);
}

// Encrypts raw secret bytes. "secretbox" is libsodium's standard authenticated
// encryption: it also detects any change to the stored text. A fresh random
// "nonce" is used each time and stored in front of the encrypted bytes.
function second_step_seal(int $user_id, string $raw): string {
	$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
	return base64_encode($nonce . sodium_crypto_secretbox($raw, $nonce, second_step_key($user_id)));
}

// Opens stored text made by second_step_seal. Returns null if it can't be
// opened (the salts changed, or the text was altered).
function second_step_open(int $user_id, string $stored): ?string {
	$bytes = base64_decode($stored, true);
	if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
		return null;
	}
	$nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
	$plain = sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, second_step_key($user_id));
	return $plain === false ? null : $plain;
}

// ---------------------------------------------------------------------------
// State
// ---------------------------------------------------------------------------

// Reads one meta value as text ('' if missing). WordPress keeps meta as text,
// so a saved number comes back as its digits.
function second_step_meta_text(int $user_id, string $key): string {
	$value = get_user_meta($user_id, $key, true);
	return is_string($value) || is_int($value) ? (string) $value : '';
}

// Is the second step on for this person?
function second_step_is_on(int $user_id): bool {
	return second_step_meta_text($user_id, META_SECRET) !== '';
}

// The person's secret as raw bytes, or null if it is off or can't be read.
function second_step_secret(int $user_id): ?string {
	$stored = second_step_meta_text($user_id, META_SECRET);
	return $stored === '' ? null : second_step_open($user_id, $stored);
}

// Is this person in a role that is asked to have a second step?
function second_step_expected_for(\WP_User $user): bool {
	return array_intersect(SECOND_STEP_ROLES, (array) $user->roles) !== [];
}

// Removes everything second-step from a person: used by turn-off and reset.
function second_step_forget(int $user_id): void {
	foreach (SECOND_STEP_META as $key) {
		delete_user_meta($user_id, $key);
	}
}

// ---------------------------------------------------------------------------
// The lock after wrong codes
// ---------------------------------------------------------------------------

// Seconds left in the pause, or 0 if app codes are not paused.
function second_step_locked(int $user_id, int $now): int {
	$lock = get_user_meta($user_id, META_LOCK, true);
	$until = is_array($lock) ? (int) ($lock['until'] ?? 0) : 0;
	return $until > $now ? $until - $now : 0;
}

// Counts one wrong code. Wrong codes older than 15 minutes are forgotten. The
// fifth wrong code in a row starts the pause, and that one moment is written
// to the audit log (only the moment, never every try, so the log can't be flooded).
function second_step_fail(int $user_id, int $now): void {
	$lock = get_user_meta($user_id, META_LOCK, true);
	$fails = is_array($lock) ? (int) ($lock['fails'] ?? 0) : 0;
	$last = is_array($lock) ? (int) ($lock['last'] ?? 0) : 0;
	if ($now - $last >= SECOND_STEP_LOCK_SECONDS) {
		$fails = 0;
	}
	$fails++;
	$until = 0;
	if ($fails >= SECOND_STEP_FAILS) {
		$until = $now + SECOND_STEP_LOCK_SECONDS;
		audit_log('second_step_locked', 'Too many wrong second-step codes: app codes were paused for one account.', 'user #' . $user_id);
	}
	update_user_meta($user_id, META_LOCK, ['fails' => $fails, 'last' => $now, 'until' => $until]);
}

// A right code: forget the wrong ones.
function second_step_fail_clear(int $user_id): void {
	delete_user_meta($user_id, META_LOCK);
}

// ---------------------------------------------------------------------------
// Recovery codes
// ---------------------------------------------------------------------------

// One new recovery code, such as "K7QM-2XWD-9PBH".
function recovery_make(): string {
	$text = '';
	$last = strlen(RECOVERY_ALPHABET) - 1;
	for ($i = 0; $i < RECOVERY_LENGTH; $i++) {
		$text .= RECOVERY_ALPHABET[random_int(0, $last)];
	}
	return implode('-', str_split($text, 4));
}

// Capitals only, letters and digits only. So "k7qm 2xwd-9pbh" and
// "K7QM-2XWD-9PBH" are the same code.
function recovery_normalise(string $typed): string {
	return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $typed));
}

// The stored fingerprint of a code. The code is long and random, so a plain
// SHA-256 is enough. The person's number is mixed in so the same code on two
// accounts would not look the same. No salt is used on purpose: recovery codes
// must keep working even if the site's salts change.
function recovery_hash(int $user_id, string $normalised): string {
	return hash('sha256', 'dojo-recovery:' . $user_id . ':' . $normalised);
}

// Makes a fresh set, replacing any old set, and returns the codes in readable
// form. This is the only moment they exist readably: they are shown once.
function recovery_generate(int $user_id): array {
	$codes = [];
	$hashes = [];
	while (count($codes) < RECOVERY_COUNT) {
		$code = recovery_make();
		$hash = recovery_hash($user_id, recovery_normalise($code));
		if (!in_array($hash, $hashes, true)) {
			$codes[] = $code;
			$hashes[] = $hash;
		}
	}
	update_user_meta($user_id, META_RECOVERY, $hashes);
	return $codes;
}

// How many recovery codes are left.
function recovery_left(int $user_id): int {
	$stored = get_user_meta($user_id, META_RECOVERY, true);
	return is_array($stored) ? count($stored) : 0;
}

// Tries a typed recovery code. If it matches, it is removed so it works only
// once, and true is returned. Every stored code is compared (no early stop),
// with hash_equals, so timing tells nothing.
function recovery_use(int $user_id, string $typed): bool {
	$stored = get_user_meta($user_id, META_RECOVERY, true);
	if (!is_array($stored) || $stored === []) {
		return false;
	}
	$given = recovery_hash($user_id, recovery_normalise($typed));
	$found = null;
	foreach ($stored as $index => $hash) {
		if (is_string($hash) && hash_equals($hash, $given)) {
			$found = $index;
		}
	}
	if ($found === null) {
		return false;
	}
	unset($stored[$found]);
	update_user_meta($user_id, META_RECOVERY, array_values($stored));
	return true;
}

// ---------------------------------------------------------------------------
// Checking a code
// ---------------------------------------------------------------------------

// Makes a result. "code" says what happened:
//   ok          the code was right
//   empty       nothing was typed
//   not_digits  (checks only) what was typed is not six digits
//   wrong       the code was not right
//   replayed    a right code, but already used
//   locked      too many wrong codes: "wait" is the seconds left
//   unreadable  the secret can't be read (the site's salts changed)
//   not_set     the second step is not on
//   error       an unexpected PHP error happened (see second_step_attempt)
function second_step_result(string $code, array $more = []): array {
	return array_merge(['ok' => $code === 'ok', 'code' => $code, 'method' => '', 'drift' => 0, 'wait' => 0, 'left' => 0], $more);
}

// Runs one second-step action and never lets an unexpected PHP error through.
// If anything goes wrong inside, the error is noted in the server's error log
// (the error's class and message only: no codes, no secrets), nothing is
// changed and the answer is "error". It fails closed: at sign-in an "error"
// means the person is NOT let in. Without this, a bug would show WordPress's
// blank "critical error" page.
function second_step_attempt(callable $action): array {
	try {
		return $action();
	} catch (\Throwable $problem) {
		error_log('Dojo Club second step: ' . get_class($problem) . ': ' . $problem->getMessage());
		return second_step_result('error');
	}
}

// Sorts what a person typed. Six digits (spaces and dashes allowed, "123 456")
// is an app code. Anything else is treated as a recovery code.
function second_step_split(string $typed): array {
	$typed = trim($typed);
	if ($typed === '') {
		return ['kind' => 'empty', 'value' => ''];
	}
	$digits = (string) preg_replace('/[\s-]+/', '', $typed);
	if (preg_match('/^[0-9]{' . TOTP_DIGITS . '}$/', $digits) === 1) {
		return ['kind' => 'totp', 'value' => $digits];
	}
	return ['kind' => 'recovery', 'value' => $typed];
}

// Checks six digits against a secret, with the lock and replay rules.
// $use says whether to remember the code as used. Signing in does; a plain
// "check a code" does not, so checking never blocks the next sign-in.
function second_step_try_totp(int $user_id, string $raw_secret, string $digits, int $now, bool $use): array {
	$wait = second_step_locked($user_id, $now);
	if ($wait > 0) {
		return second_step_result('locked', ['wait' => $wait]);
	}
	$match = totp_match($raw_secret, $digits, $now);
	if ($match === null) {
		second_step_fail($user_id, $now);
		return second_step_result('wrong');
	}
	// A code whose step is not newer than the last accepted one was already used.
	if ($match['step'] <= (int) second_step_meta_text($user_id, META_LAST)) {
		second_step_fail($user_id, $now);
		return second_step_result('replayed');
	}
	if ($use) {
		update_user_meta($user_id, META_LAST, $match['step']);
	}
	second_step_fail_clear($user_id);
	return second_step_result('ok', ['method' => 'totp', 'drift' => $match['drift']]);
}

// Checks what a person typed against their second step: an app code OR a
// recovery code. Used when signing in, turning off, and making new recovery codes.
function second_step_verify(int $user_id, string $typed, ?int $now = null): array {
	$now ??= time();
	if (!second_step_is_on($user_id)) {
		return second_step_result('not_set');
	}
	$part = second_step_split($typed);
	if ($part['kind'] === 'empty') {
		return second_step_result('empty');
	}
	if ($part['kind'] === 'recovery') {
		if (recovery_use($user_id, $part['value'])) {
			second_step_fail_clear($user_id);
			return second_step_result('ok', ['method' => 'recovery', 'left' => recovery_left($user_id)]);
		}
		second_step_fail($user_id, $now);
		return second_step_result('wrong');
	}
	$secret = second_step_secret($user_id);
	if ($secret === null) {
		return second_step_result('unreadable');
	}
	return second_step_try_totp($user_id, $secret, $part['value'], $now, true);
}

// "Check a code": is the app working? Six digits only. Nothing is signed in
// and the code is not marked as used.
function second_step_check(int $user_id, string $typed, ?int $now = null): array {
	$now ??= time();
	if (!second_step_is_on($user_id)) {
		return second_step_result('not_set');
	}
	$part = second_step_split($typed);
	if ($part['kind'] === 'empty') {
		return second_step_result('empty');
	}
	if ($part['kind'] !== 'totp') {
		return second_step_result('not_digits');
	}
	$secret = second_step_secret($user_id);
	if ($secret === null) {
		return second_step_result('unreadable');
	}
	return second_step_try_totp($user_id, $secret, $part['value'], $now, false);
}

// ---------------------------------------------------------------------------
// Setting up, turning off, resetting
// ---------------------------------------------------------------------------

// The secret waiting to be confirmed (raw bytes), made now if there is none.
function second_step_begin(int $user_id): string {
	$stored = second_step_meta_text($user_id, META_PENDING);
	$raw = $stored === '' ? null : second_step_open($user_id, $stored);
	if ($raw === null) {
		$raw = totp_secret_new();
		update_user_meta($user_id, META_PENDING, second_step_seal($user_id, $raw));
	}
	return $raw;
}

// Throws the waiting secret away and makes another ("Start again").
function second_step_restart(int $user_id): string {
	delete_user_meta($user_id, META_PENDING);
	return second_step_begin($user_id);
}

// Turns the second step on, if the first code from the app is right. On
// success the result holds the new recovery codes (shown once).
function second_step_confirm(int $user_id, string $typed, ?int $now = null): array {
	$now ??= time();
	if (second_step_is_on($user_id)) {
		return second_step_result('already_on');
	}
	$part = second_step_split($typed);
	if ($part['kind'] === 'empty') {
		return second_step_result('empty');
	}
	if ($part['kind'] !== 'totp') {
		return second_step_result('not_digits');
	}
	$stored = second_step_meta_text($user_id, META_PENDING);
	$raw = $stored === '' ? null : second_step_open($user_id, $stored);
	if ($raw === null) {
		return second_step_result('no_pending');
	}
	$result = second_step_try_totp($user_id, $raw, $part['value'], $now, true);
	if (!$result['ok']) {
		return $result;
	}
	update_user_meta($user_id, META_SECRET, second_step_seal($user_id, $raw));
	delete_user_meta($user_id, META_PENDING);
	audit_log('second_step_enabled', 'A second step was turned on for one account.', 'user #' . $user_id);
	$result['recovery'] = recovery_generate($user_id);
	return $result;
}

// Turns the second step off. Needs a current app code or a recovery code, so
// someone at an unlocked computer can't switch it off.
function second_step_disable(int $user_id, string $typed, ?int $now = null): array {
	$result = second_step_verify($user_id, $typed, $now);
	if ($result['ok']) {
		second_step_forget($user_id);
		audit_log('second_step_disabled', 'A second step was turned off by its owner.', 'user #' . $user_id);
	}
	return $result;
}

// Replaces the recovery codes with a new set (the old ones stop working).
// Needs a current app code or a recovery code.
function second_step_new_recovery(int $user_id, string $typed, ?int $now = null): array {
	$result = second_step_verify($user_id, $typed, $now);
	if ($result['ok']) {
		$result['recovery'] = recovery_generate($user_id);
		audit_log('second_step_recovery_new', 'New second-step recovery codes were made for one account.', 'user #' . $user_id);
	}
	return $result;
}

// Resets someone else's second step (lost phone and no recovery codes). They
// set it up again at their next visit. Never for yourself: use "Turn off"
// (which needs a code) for that. The caller has already checked the permission.
function second_step_reset(int $user_id, int $by_user_id): bool {
	if ($user_id === $by_user_id || get_userdata($user_id) === false) {
		return false;
	}
	second_step_forget($user_id);
	audit_log('second_step_reset', 'A second step was reset for one account by someone else.', 'user #' . $user_id);
	return true;
}

// ---------------------------------------------------------------------------
// Words for people (login and screens)
// ---------------------------------------------------------------------------

// The sentence for a result. Every sentence says what happened and what to do
// next. $at_login is true for the sign-in page (where recovery codes are
// accepted in the same box).
function second_step_text(array $result, bool $at_login = false): string {
	$minutes = max(1, (int) ceil(((int) $result['wait']) / 60));
	return match ($result['code']) {
		'empty' => $at_login
			? 'Your account has a second step. Enter the 6-digit code from your authenticator app, or one recovery code, in the "Second step code" box, then sign in again.'
			: 'Nothing was entered. Type the 6-digit code from your authenticator app, then try again.',
		'not_digits' => 'That is not a 6-digit code. Type the 6 digits from your authenticator app (spaces are fine), then try again.',
		'wrong' => 'That code was not right. Check the code in your authenticator app and try again. If it keeps failing, check that your device\'s clock is correct, or use a recovery code.',
		'replayed' => 'That code was already used. Wait for the next code in your authenticator app (it changes every 30 seconds) and try again.',
		'locked' => 'Too many wrong codes. App codes are paused for about ' . $minutes . ' minute(s). A recovery code still works, or try again later.',
		'unreadable' => 'This site can no longer read your authenticator secret (the site\'s keys were probably changed). Use a recovery code, then set up your second step again. With no recovery code, ask a Champion, Safeguarding Officer, Webmaster or Technical Mentor to reset yours.',
		'not_set' => 'Your second step is not turned on. Open Second step and set it up first.',
		'already_on' => 'Your second step is already on. Nothing was changed.',
		'error' => 'Something went wrong while checking your code, and nothing was changed. Try again. If it keeps happening, tell the Webmaster: the server\'s error log has the details.',
		'no_pending' => 'Set-up had not started or has expired. Use "Start again" to get a new secret, then enter the first code.',
		default => 'Something went wrong. Nothing was changed. Try again.',
	};
}

// ---------------------------------------------------------------------------
// Counting, for the Health panel and the reset list
// ---------------------------------------------------------------------------

// Numbers only, never names: how many people hold the four roles, how many of
// them have a second step, and how many have one that can't be read.
function second_step_counts(): array {
	$required = array_map('intval', get_users(['role__in' => SECOND_STEP_ROLES, 'fields' => 'ID']));
	$on = 0;
	$unreadable = 0;
	foreach ($required as $user_id) {
		if (second_step_is_on($user_id)) {
			$on++;
			if (second_step_secret($user_id) === null) {
				$unreadable++;
			}
		}
	}
	return ['required' => count($required), 'on' => $on, 'unreadable' => $unreadable];
}

// People the reset list shows: everyone in the four roles, plus anyone else
// who has a second step on (for example an Administrator).
function second_step_people(): array {
	$people = get_users(['role__in' => SECOND_STEP_ROLES]);
	$others = get_users(['meta_key' => META_SECRET, 'meta_compare' => 'EXISTS']);
	$by_id = [];
	foreach (array_merge($people, $others) as $user) {
		$by_id[$user->ID] = $user;
	}
	return array_values($by_id);
}
