<?php
// Dojo years and sessions: the logic, with no screens (the wp-admin screens
// are in admin-years.php and admin-sessions.php, the REST routes in
// rest-sessions.php).
//
// A DOJO YEAR is one club year, such as "2026-27", with two halves and some
// breaks (school holidays and closures). "Generate year" creates one DRAFT
// session for every club day in the year that isn't in a break. "Confirm year"
// turns those drafts into PLANNED sessions. A session can then be cancelled,
// moved or given a topic.
//
// Every query here is limited to the current scope (live or test) with
// scope_where(), and every change is written to the audit log.
//
// Functions that can fail return an array: ['ok' => true, ...] on success,
// or ['ok' => false, 'errors' => ['code', ...]] on failure. The codes are
// turned into plain sentences by the screens.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The longest year we accept, in days. A guard against a typo such as 2062.
const MAX_YEAR_DAYS = 400;

// How far "Copy last year" moves every date: 52 weeks, so the weekday stays the same.
const COPY_SHIFT = 'P364D';

// ---------------------------------------------------------------------------
// Dates
// ---------------------------------------------------------------------------

// True if the text is a real date written as YYYY-MM-DD (so "2026-02-30" is not).
function date_valid(string $text): bool {
	$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));
	return $date !== false && $date->format('Y-m-d') === $text;
}

// Turns a valid YYYY-MM-DD text into a date. (Dates here are plain calendar
// dates, so UTC is used just to keep the maths simple.)
function date_obj(string $text): \DateTimeImmutable {
	return new \DateTimeImmutable($text, new \DateTimeZone('UTC'));
}

// Moves a YYYY-MM-DD date forward by the copy shift. An empty text stays empty.
function date_shift(string $text): string {
	return $text === '' ? '' : date_obj($text)->add(new \DateInterval(COPY_SHIFT))->format('Y-m-d');
}

// ---------------------------------------------------------------------------
// Years: reading
// ---------------------------------------------------------------------------

// Reads the lists held as JSON in a year row, so callers get real arrays.
function year_decode(array $row): array {
	foreach (['halves', 'breaks'] as $key) {
		$list = json_decode((string) $row[$key], true);
		$row[$key] = is_array($list) ? $list : [];
	}
	return $row;
}

// All years of the current scope, newest first.
function years_list(): array {
	global $wpdb;
	$table = years_table();
	$rows = $wpdb->get_results("SELECT * FROM {$table} WHERE " . scope_where() . ' ORDER BY starts_on DESC', ARRAY_A);
	return array_map(__NAMESPACE__ . '\\year_decode', is_array($rows) ? $rows : []);
}

// One year by its id (in the current scope), or null.
function year_get(int $id): ?array {
	global $wpdb;
	$table = years_table();
	$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d AND ", $id) . scope_where(), ARRAY_A);
	return is_array($row) ? year_decode($row) : null;
}

// How many sessions a year has in each status, for example ['draft' => 30, 'planned' => 2].
function year_counts(int $year_id): array {
	global $wpdb;
	$table = sessions_table();
	$rows = $wpdb->get_results(
		$wpdb->prepare("SELECT status, COUNT(*) AS total FROM {$table} WHERE year_id = %d AND ", $year_id) . scope_where() . ' GROUP BY status',
		ARRAY_A
	);
	$counts = [];
	foreach (is_array($rows) ? $rows : [] as $row) {
		$counts[$row['status']] = (int) $row['total'];
	}
	return $counts;
}

// ---------------------------------------------------------------------------
// Years: checking and saving
// ---------------------------------------------------------------------------

// Checks the form input for a year and tidies it.
// $raw has: name, starts_on, ends_on, status (optional), halves (a list of
// name/starts_on/ends_on), breaks (a list of name/starts_on/ends_on).
// Rows left completely blank are ignored. Returns ['data' => [...], 'errors' => [...]].
function years_parse(array $raw): array {
	$errors = [];

	$name = trim(sanitize_text_field((string) ($raw['name'] ?? '')));
	// Letters, digits, spaces and hyphens, up to 20 characters. For example "2026-27".
	if (preg_match('/^[0-9A-Za-z -]{1,20}$/', $name) !== 1) {
		$errors[] = 'year_name';
	}

	$starts = trim((string) ($raw['starts_on'] ?? ''));
	$ends = trim((string) ($raw['ends_on'] ?? ''));
	if (!date_valid($starts) || !date_valid($ends)) {
		$errors[] = 'year_dates';
	} elseif ($ends < $starts) {
		// Dates in YYYY-MM-DD form sort correctly as plain text.
		$errors[] = 'year_order';
	} elseif (date_obj($starts)->diff(date_obj($ends))->days > MAX_YEAR_DAYS) {
		$errors[] = 'year_long';
	}

	$status = (string) ($raw['status'] ?? 'draft');
	if (!in_array($status, YEAR_STATUSES, true)) {
		$status = 'draft';
	}

	// Halves and breaks share the same checks: a valid start and end date, end not before start.
	$halves = years_parse_ranges($raw['halves'] ?? [], true, 'year_half', $errors);
	$breaks = years_parse_ranges($raw['breaks'] ?? [], false, 'year_break', $errors);

	return [
		'data' => [
			'name' => $name,
			'starts_on' => $starts,
			'ends_on' => $ends,
			'status' => $status,
			'halves' => $halves,
			'breaks' => $breaks,
		],
		'errors' => array_values(array_unique($errors)),
	];
}

// Checks a list of date ranges (halves or breaks). Blank rows are skipped.
// $needs_name: halves must have a name. $error: the code added to $errors on a bad row.
function years_parse_ranges(mixed $rows, bool $needs_name, string $error, array &$errors): array {
	$clean = [];
	if (!is_array($rows)) {
		return $clean;
	}
	foreach ($rows as $row) {
		if (!is_array($row)) {
			continue;
		}
		$name = limit_text(trim(sanitize_text_field((string) ($row['name'] ?? ''))), 40);
		$starts = trim((string) ($row['starts_on'] ?? ''));
		$ends = trim((string) ($row['ends_on'] ?? ''));
		if ($name === '' && $starts === '' && $ends === '') {
			continue; // A blank row.
		}
		if (!date_valid($starts) || !date_valid($ends) || $ends < $starts || ($needs_name && $name === '')) {
			$errors[] = $error;
			continue;
		}
		$clean[] = ['name' => $name, 'starts_on' => $starts, 'ends_on' => $ends];
	}
	return $clean;
}

// Creates a year ($id null) or updates one. Returns ['ok' => true, 'id' => id], or errors.
function year_save(?int $id, array $raw): array {
	global $wpdb;
	$table = years_table();
	$scope = scope_require();

	$parsed = years_parse($raw);
	if ($parsed['errors'] !== []) {
		return ['ok' => false, 'errors' => $parsed['errors']];
	}
	$data = $parsed['data'];

	// A name can be used once per scope. (The database also enforces this.)
	$taken = $wpdb->get_var(
		$wpdb->prepare("SELECT id FROM {$table} WHERE name = %s AND id <> %d AND ", $data['name'], (int) $id) . scope_where()
	);
	if ($taken !== null) {
		return ['ok' => false, 'errors' => ['year_exists']];
	}

	$row = [
		'name' => $data['name'],
		'starts_on' => $data['starts_on'],
		'ends_on' => $data['ends_on'],
		'halves' => wp_json_encode($data['halves']),
		'breaks' => wp_json_encode($data['breaks']),
		'status' => $data['status'],
	];

	if ($id === null) {
		$row['scope'] = $scope;
		$ok = $wpdb->insert($table, $row, ['%s', '%s', '%s', '%s', '%s', '%s', '%s']);
		if ($ok === false) {
			return ['ok' => false, 'errors' => ['db']];
		}
		$new_id = (int) $wpdb->insert_id;
		audit_log('year_created', 'A dojo year was created.', 'scope ' . $scope . ', year ' . $data['name']);
		return ['ok' => true, 'id' => $new_id];
	}

	if (year_get($id) === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	$ok = $wpdb->update($table, $row, ['id' => $id, 'scope' => $scope], ['%s', '%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
	if ($ok === false) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('year_updated', 'A dojo year was edited.', 'scope ' . $scope . ', year ' . $data['name']);
	return ['ok' => true, 'id' => $id];
}

// ---------------------------------------------------------------------------
// Years: generate, confirm, copy
// ---------------------------------------------------------------------------

// Creates a DRAFT session for every club weekday between the year's start and
// end dates, except days inside a break. Safe to run again: a date that
// already has a session (in this scope) is left alone and counted as existing.
// Returns ['ok' => true, 'created' => n, 'existing' => n].
function year_generate(int $id): array {
	global $wpdb;
	$year = year_get($id);
	if ($year === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($year['status'] === 'archived') {
		return ['ok' => false, 'errors' => ['year_archived']];
	}

	// The club's weekday from the settings, as a number 1 (Monday) to 7 (Sunday).
	$weekday = array_search(settings_value('weekday'), WEEKDAYS, true);
	$weekday = $weekday === false ? 2 : $weekday + 1;

	$table = sessions_table();
	$scope = scope_require();
	$created = 0;
	$existing = 0;

	$day = date_obj($year['starts_on']);
	$last = date_obj($year['ends_on']);
	$one_day = new \DateInterval('P1D');

	while ($day <= $last) {
		$date = $day->format('Y-m-d');
		if ((int) $day->format('N') === $weekday && !date_in_breaks($date, $year['breaks'])) {
			// INSERT IGNORE skips a row the unique key (scope + date) would refuse.
			// It returns 1 if a row was added and 0 if the date already had one.
			$added = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (scope, year_id, session_on, status) VALUES (%s, %d, %s, 'draft')",
					$scope,
					$id,
					$date
				)
			);
			if ($added === 1) {
				$created++;
			} else {
				$existing++;
			}
		}
		$day = $day->add($one_day);
	}

	audit_log('year_generated', 'Sessions were generated for a dojo year.', 'scope ' . $scope . ', year ' . $year['name'] . ', created ' . $created . ', already existed ' . $existing);
	return ['ok' => true, 'created' => $created, 'existing' => $existing];
}

// True if the date falls inside any of the break ranges (the ends are included).
function date_in_breaks(string $date, array $breaks): bool {
	foreach ($breaks as $break) {
		if ($date >= $break['starts_on'] && $date <= $break['ends_on']) {
			return true;
		}
	}
	return false;
}

// Confirms a year: its draft sessions become PLANNED, and the year becomes ACTIVE.
// Returns ['ok' => true, 'confirmed' => n].
function year_confirm(int $id): array {
	global $wpdb;
	$year = year_get($id);
	if ($year === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($year['status'] === 'archived') {
		return ['ok' => false, 'errors' => ['year_archived']];
	}

	$sessions = sessions_table();
	$confirmed = $wpdb->query(
		$wpdb->prepare("UPDATE {$sessions} SET status = 'planned' WHERE year_id = %d AND status = 'draft' AND ", $id) . scope_where()
	);
	$wpdb->update(years_table(), ['status' => 'active'], ['id' => $id, 'scope' => scope_require()], ['%s'], ['%d', '%s']);

	$confirmed = is_int($confirmed) ? $confirmed : 0;
	audit_log('year_confirmed', 'A dojo year was confirmed.', 'scope ' . scope_require() . ', year ' . $year['name'] . ', sessions confirmed ' . $confirmed);
	return ['ok' => true, 'confirmed' => $confirmed];
}

// Makes a NEW draft year from an existing one, moving every date forward 52
// weeks so the weekday stays the same. No sessions are copied: use Generate.
// Returns the same as year_save().
function year_copy(int $source_id, string $new_name): array {
	$source = year_get($source_id);
	if ($source === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}

	$shift = static fn(array $range): array => [
		'name' => $range['name'],
		'starts_on' => date_shift($range['starts_on']),
		'ends_on' => date_shift($range['ends_on']),
	];

	return year_save(
		null,
		[
			'name' => $new_name,
			'starts_on' => date_shift($source['starts_on']),
			'ends_on' => date_shift($source['ends_on']),
			'status' => 'draft',
			'halves' => array_map($shift, $source['halves']),
			'breaks' => array_map($shift, $source['breaks']),
		]
	);
}

// ---------------------------------------------------------------------------
// Sessions
// ---------------------------------------------------------------------------

// All sessions of a year, oldest first.
function sessions_for_year(int $year_id): array {
	global $wpdb;
	$table = sessions_table();
	$rows = $wpdb->get_results(
		$wpdb->prepare("SELECT * FROM {$table} WHERE year_id = %d AND ", $year_id) . scope_where() . ' ORDER BY session_on ASC',
		ARRAY_A
	);
	return is_array($rows) ? $rows : [];
}

// One session by id (in the current scope), or null.
function session_get(int $id): ?array {
	global $wpdb;
	$table = sessions_table();
	$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d AND ", $id) . scope_where(), ARRAY_A);
	return is_array($row) ? $row : null;
}

// A session by its date (in the current scope), or null.
function session_get_by_date(string $date): ?array {
	global $wpdb;
	$table = sessions_table();
	$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE session_on = %s AND ", $date) . scope_where(), ARRAY_A);
	return is_array($row) ? $row : null;
}

// Changes some columns of a session, in the current scope. Returns true on success.
function session_update_row(int $id, array $values): bool {
	global $wpdb;
	$formats = array_fill(0, count($values), '%s');
	$result = $wpdb->update(sessions_table(), $values, ['id' => $id, 'scope' => scope_require()], $formats, ['%d', '%s']);
	return $result !== false;
}

// Cancels a planned or changed session, with a message the public can read.
function session_cancel(int $id, string $message): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if (!in_array($session['status'], ['planned', 'changed'], true)) {
		return ['ok' => false, 'errors' => ['session_state']];
	}
	$message = limit_text(trim(sanitize_text_field($message)), 255);
	if (!session_update_row($id, ['status' => 'cancelled', 'public_message' => $message])) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('session_cancelled', 'A session was cancelled.', 'scope ' . scope_require() . ', date ' . $session['session_on']);
	return ['ok' => true];
}

// Puts a cancelled session back to PLANNED, and clears its message.
function session_reinstate(int $id): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($session['status'] !== 'cancelled') {
		return ['ok' => false, 'errors' => ['session_state']];
	}
	if (!session_update_row($id, ['status' => 'planned', 'public_message' => ''])) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('session_reinstated', 'A cancelled session was reinstated.', 'scope ' . scope_require() . ', date ' . $session['session_on']);
	return ['ok' => true];
}

// Moves a session to another date inside the same dojo year. A planned session
// becomes "changed"; a draft stays a draft. A cancelled session can't be moved
// (reinstate it first).
function session_move(int $id, string $new_date): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($session['status'] === 'cancelled') {
		return ['ok' => false, 'errors' => ['session_state']];
	}
	$new_date = trim($new_date);
	if (!date_valid($new_date)) {
		return ['ok' => false, 'errors' => ['session_date']];
	}
	$year = year_get((int) $session['year_id']);
	if ($year === null || $new_date < $year['starts_on'] || $new_date > $year['ends_on']) {
		return ['ok' => false, 'errors' => ['session_outside']];
	}
	if ($new_date === $session['session_on']) {
		return ['ok' => false, 'errors' => ['session_same']];
	}
	if (session_get_by_date($new_date) !== null) {
		return ['ok' => false, 'errors' => ['session_taken']];
	}

	$status = $session['status'] === 'draft' ? 'draft' : 'changed';
	if (!session_update_row($id, ['session_on' => $new_date, 'status' => $status])) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('session_moved', 'A session was moved to another date.', 'scope ' . scope_require() . ', from ' . $session['session_on'] . ' to ' . $new_date);
	return ['ok' => true];
}

// Edits a session's topic, public message, times and venue.
// Times are "HH:MM" or empty (empty means "use the club settings").
function session_update(int $id, array $raw): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}

	$values = [
		'topic' => limit_text(trim(sanitize_text_field((string) ($raw['topic'] ?? ''))), 120),
		'public_message' => limit_text(trim(sanitize_text_field((string) ($raw['public_message'] ?? ''))), 255),
		'venue_name' => limit_text(trim(sanitize_text_field((string) ($raw['venue_name'] ?? ''))), 120),
	];
	// A time is two digits 00-23, a colon, two digits 00-59, or empty.
	foreach (['start_time', 'end_time'] as $key) {
		$time = trim((string) ($raw[$key] ?? ''));
		if ($time !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
			return ['ok' => false, 'errors' => ['session_time']];
		}
		$values[$key] = $time;
	}

	if (!session_update_row($id, $values)) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('session_updated', 'A session was edited.', 'scope ' . scope_require() . ', date ' . $session['session_on']);
	return ['ok' => true];
}

// Deletes a DRAFT session. A confirmed session can only be cancelled.
function session_delete_draft(int $id): array {
	global $wpdb;
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($session['status'] !== 'draft') {
		return ['ok' => false, 'errors' => ['session_state']];
	}
	$wpdb->delete(sessions_table(), ['id' => $id, 'scope' => scope_require()], ['%d', '%s']);
	audit_log('session_deleted', 'A draft session was deleted.', 'scope ' . scope_require() . ', date ' . $session['session_on']);
	return ['ok' => true];
}

// ---------------------------------------------------------------------------
// Sessions: the shape shown to the club site
// ---------------------------------------------------------------------------

// The statuses the club site may see. Drafts are never shown.
const PUBLIC_SESSION_STATUSES = ['planned', 'cancelled', 'changed'];

// A session as the REST API returns it. No ids. A blank time or venue falls
// back to the club settings.
function session_public(array $row): array {
	$settings = settings_get();
	$has_venue = $row['venue_name'] !== '';
	return [
		'date' => $row['session_on'],
		'weekday' => strtolower(date_obj($row['session_on'])->format('l')),
		'status' => $row['status'],
		'start_time' => $row['start_time'] !== '' ? $row['start_time'] : $settings['start_time'],
		'end_time' => $row['end_time'] !== '' ? $row['end_time'] : $settings['end_time'],
		'venue' => $has_venue ? $row['venue_name'] : $settings['venue_name'],
		// The settings' address only belongs to the settings' venue.
		'address' => $has_venue ? '' : $settings['venue_address'],
		'topic' => $row['topic'],
		'message' => $row['public_message'],
	];
}
