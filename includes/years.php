<?php
// Dojo years and sessions: the logic, with no screens (the wp-admin screens
// are in admin-years.php and admin-sessions.php, the REST routes in
// rest-sessions.php).
//
// A DOJO YEAR is one club year, such as "2026-27", with two halves and some
// breaks (school holidays and closures). "New Year" creates the year AND its
// sessions in one go: either one session for every club day that isn't in a
// break, or the dates of an earlier year moved forward 52 weeks. Sessions are
// planned from the start (there are no drafts). A session can then be
// cancelled, reinstated, moved or given a topic, and one-off sessions can be
// added by hand. "End Year" archives a year once it has no future sessions
// left, and a year added by mistake can be deleted.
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

// All years of the current scope (or of $scope, to read the other one), newest first.
function years_list(?string $scope = null): array {
	global $wpdb;
	$table = years_table();
	$rows = $wpdb->get_results("SELECT * FROM {$table} WHERE " . scope_where($scope) . ' ORDER BY starts_on DESC', ARRAY_A);
	return array_map(__NAMESPACE__ . '\\year_decode', is_array($rows) ? $rows : []);
}

// One year by its id (in the current scope, or in $scope), or null.
function year_get(int $id, ?string $scope = null): ?array {
	global $wpdb;
	$table = years_table();
	$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d AND ", $id) . scope_where($scope), ARRAY_A);
	return is_array($row) ? year_decode($row) : null;
}

// How many sessions a year has in each status, for example ['planned' => 30, 'cancelled' => 2].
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
// $raw has: name, starts_on, ends_on, halves (a list of name/starts_on/ends_on),
// breaks (a list of name/starts_on/ends_on).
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

	// Halves and breaks share the same checks: a valid start and end date, end not before start.
	$halves = years_parse_ranges($raw['halves'] ?? [], true, 'year_half', $errors);
	$breaks = years_parse_ranges($raw['breaks'] ?? [], false, 'year_break', $errors);

	return [
		'data' => [
			'name' => $name,
			'starts_on' => $starts,
			'ends_on' => $ends,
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
// Editing a year changes only the year itself, never its sessions.
function year_save(?int $id, array $raw): array {
	global $wpdb;
	$table = years_table();
	$sessions_table = sessions_table();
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
	];

	if ($id === null) {
		$row['scope'] = $scope;
		$row['status'] = 'active';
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
	// New dates must still contain every session the year already has.
	$outside = (int) $wpdb->get_var(
		$wpdb->prepare("SELECT COUNT(*) FROM {$sessions_table} WHERE year_id = %d AND (session_on < %s OR session_on > %s) AND ", $id, $data['starts_on'], $data['ends_on']) . scope_where()
	);
	if ($outside > 0) {
		return ['ok' => false, 'errors' => ['year_sessions_outside']];
	}
	$ok = $wpdb->update($table, $row, ['id' => $id, 'scope' => $scope], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
	if ($ok === false) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('year_updated', 'A dojo year was edited.', 'scope ' . $scope . ', year ' . $data['name']);
	return ['ok' => true, 'id' => $id];
}

// ---------------------------------------------------------------------------
// Years: New Year, End Year, delete
// ---------------------------------------------------------------------------

// The New Year button: creates the year, then its sessions.
// $copy_ref says where the session dates come from: "0" for the club weekday, or
// an earlier year to copy from, written "ID" (a year in this scope) or "live:ID"
// (a Live year, allowed only when creating a Test year). See year_ref_parse().
// Returns ['ok' => true, 'id' => n, 'created' => n, 'skipped' => n], or errors.
// "skipped" counts dates left out because they fall in a break or outside the year.
function year_create(array $raw, string $copy_ref = '0'): array {
	$source = null;
	$source_scope = scope_require();
	if ($copy_ref !== '' && $copy_ref !== '0') {
		[$source_id, $source_scope] = year_ref_parse($copy_ref);
		$source = $source_id > 0 ? year_get($source_id, $source_scope) : null;
		if ($source === null) {
			return ['ok' => false, 'errors' => ['not_found']];
		}
	}

	$saved = year_save(null, $raw);
	if (!$saved['ok']) {
		return $saved;
	}
	$year = year_get((int) $saved['id']);
	if ($year === null) {
		return ['ok' => false, 'errors' => ['db']];
	}

	$counts = $source === null ? year_generate($year) : year_copy_sessions($year, $source, $source_scope);
	audit_log(
		'sessions_created',
		'Sessions were created for a new dojo year.',
		'scope ' . scope_require() . ', year ' . $year['name'] . ', ' . ($source === null ? 'from the club weekday' : 'copied from ' . $source_scope . ' year ' . $source['name']) . ', created ' . $counts['created'] . ', skipped ' . $counts['skipped']
	);
	return ['ok' => true, 'id' => (int) $year['id'], 'created' => $counts['created'], 'skipped' => $counts['skipped']];
}

// Adds one planned session. Returns true if it was added, false if the date
// already has a session in this scope (the unique key refuses a second one,
// and INSERT IGNORE turns that refusal into "added 0 rows").
// $values may hold start_time, end_time, venue_name and topic.
function session_insert(int $year_id, string $date, bool $oneoff = false, array $values = []): bool {
	global $wpdb;
	$table = sessions_table();
	$values = array_merge(['start_time' => '', 'end_time' => '', 'venue_name' => '', 'topic' => ''], $values);
	$added = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$table} (scope, year_id, session_on, start_time, end_time, venue_name, status, topic, is_oneoff) VALUES (%s, %d, %s, %s, %s, %s, 'planned', %s, %d)",
			scope_require(),
			$year_id,
			$date,
			$values['start_time'],
			$values['end_time'],
			$values['venue_name'],
			$values['topic'],
			$oneoff ? 1 : 0
		)
	);
	return $added === 1;
}

// Creates a planned session for every club weekday between the year's start and
// end dates, except days inside a break. Returns ['created' => n, 'skipped' => n]
// where "skipped" counts dates that already had a session.
function year_generate(array $year): array {
	// The club's weekday from the settings, as a number 1 (Monday) to 7 (Sunday).
	$weekday = array_search(settings_value('weekday'), WEEKDAYS, true);
	$weekday = $weekday === false ? 2 : $weekday + 1;

	$created = 0;
	$skipped = 0;
	$day = date_obj($year['starts_on']);
	$last = date_obj($year['ends_on']);
	$one_day = new \DateInterval('P1D');

	while ($day <= $last) {
		$date = $day->format('Y-m-d');
		if ((int) $day->format('N') === $weekday && !date_in_breaks($date, $year['breaks'])) {
			session_insert((int) $year['id'], $date) ? $created++ : $skipped++;
		}
		$day = $day->add($one_day);
	}
	return ['created' => $created, 'skipped' => $skipped];
}

// Creates the new year's sessions from an earlier year: every regular session of
// that year (not one-offs, and not cancelled ones) moved forward 52 weeks, so the
// weekday stays the same. A date that falls in one of the NEW year's breaks, or
// outside the new year, is left out and counted as skipped. $source_scope is
// the scope the earlier year lives in (only its dates are read).
function year_copy_sessions(array $year, array $source, string $source_scope): array {
	global $wpdb;
	$table = sessions_table();
	$rows = $wpdb->get_results(
		$wpdb->prepare("SELECT session_on FROM {$table} WHERE year_id = %d AND is_oneoff = 0 AND status <> 'cancelled' AND ", (int) $source['id']) . scope_where($source_scope) . ' ORDER BY session_on ASC',
		ARRAY_A
	);

	$created = 0;
	$skipped = 0;
	foreach (is_array($rows) ? $rows : [] as $row) {
		$date = date_shift($row['session_on']);
		if ($date < $year['starts_on'] || $date > $year['ends_on'] || date_in_breaks($date, $year['breaks'])) {
			$skipped++;
			continue;
		}
		session_insert((int) $year['id'], $date) ? $created++ : $skipped++;
	}
	return ['created' => $created, 'skipped' => $skipped];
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

// The values for the New Year form when "start from an earlier year" is chosen:
// that year's dates, halves and breaks moved forward 52 weeks. Never the name.
function year_shifted_values(array $source, string $ref): array {
	$shift = static fn(array $range): array => [
		'name' => $range['name'],
		'starts_on' => date_shift($range['starts_on']),
		'ends_on' => date_shift($range['ends_on']),
	];
	return [
		'name' => '',
		'starts_on' => date_shift($source['starts_on']),
		'ends_on' => date_shift($source['ends_on']),
		'halves' => array_map($shift, $source['halves']),
		'breaks' => array_map($shift, $source['breaks']),
		'copy_from' => $ref,
	];
}

// Reads a "take the dates from" choice: "ID" is a year in the current scope,
// "live:ID" a Live year (allowed only while working in Test data, because dates
// are only ever copied from Live into Test, never the other way).
// Returns [id, scope]; an id of 0 means the choice was not valid.
function year_ref_parse(string $ref): array {
	$scope = scope_require();
	if (preg_match('/^(\d+)$/', $ref, $m) === 1) {
		return [(int) $m[1], $scope];
	}
	if ($scope === 'test' && preg_match('/^live:(\d+)$/', $ref, $m) === 1) {
		return [(int) $m[1], 'live'];
	}
	return [0, $scope];
}

// Today's date (YYYY-MM-DD) in the club's timezone.
function club_today(): string {
	return (new \DateTimeImmutable('now', new \DateTimeZone((string) settings_value('timezone'))))->format('Y-m-d');
}

// How many sessions of a year are still to come and not cancelled. A year can
// only be ended when this is 0.
function year_open_future(int $year_id): int {
	global $wpdb;
	$table = sessions_table();
	return (int) $wpdb->get_var(
		$wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE year_id = %d AND status IN ('planned','changed') AND session_on >= %s AND ", $year_id, club_today()) . scope_where()
	);
}

// The End Year button: archives an active year that has no future sessions left.
function year_end(int $id): array {
	global $wpdb;
	$year = year_get($id);
	if ($year === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($year['status'] !== 'active') {
		return ['ok' => false, 'errors' => ['year_ended']];
	}
	if (year_open_future($id) > 0) {
		return ['ok' => false, 'errors' => ['year_open']];
	}
	$wpdb->update(years_table(), ['status' => 'archived'], ['id' => $id, 'scope' => scope_require()], ['%s'], ['%d', '%s']);
	audit_log('year_ended', 'A dojo year was ended.', 'scope ' . scope_require() . ', year ' . $year['name']);
	return ['ok' => true];
}

// Deletes a year AND all its sessions, for a year created by mistake. The caller
// must type the year's name as a safeguard. (Once attendance or polls hang off
// sessions, this will be refused for a year that has any.)
function year_delete(int $id, string $typed_name): array {
	global $wpdb;
	$year = year_get($id);
	if ($year === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if (trim($typed_name) !== $year['name']) {
		return ['ok' => false, 'errors' => ['delete_name']];
	}
	$scope = scope_require();
	$wpdb->delete(sessions_table(), ['year_id' => $id, 'scope' => $scope], ['%d', '%s']);
	$wpdb->delete(years_table(), ['id' => $id, 'scope' => $scope], ['%d', '%s']);
	audit_log('year_deleted', 'A dojo year and its sessions were deleted.', 'scope ' . $scope . ', year ' . $year['name']);
	return ['ok' => true];
}

// The active year (in the current scope) whose dates contain this date, or null.
// One-off sessions are attached to it.
function year_for_date(string $date): ?array {
	global $wpdb;
	$table = years_table();
	$row = $wpdb->get_row(
		$wpdb->prepare("SELECT * FROM {$table} WHERE status = 'active' AND starts_on <= %s AND ends_on >= %s AND ", $date, $date) . scope_where() . ' ORDER BY starts_on DESC LIMIT 1',
		ARRAY_A
	);
	return is_array($row) ? year_decode($row) : null;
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

// The next sessions that are still on (planned or changed) from today, oldest first.
function sessions_upcoming(int $limit): array {
	global $wpdb;
	$table = sessions_table();
	$rows = $wpdb->get_results(
		$wpdb->prepare("SELECT * FROM {$table} WHERE status IN ('planned','changed') AND session_on >= %s AND ", club_today()) . scope_where() . $wpdb->prepare(' ORDER BY session_on ASC LIMIT %d', $limit),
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

// Cancels a planned or changed session. $log is false when many sessions are
// cancelled together (the caller then writes one audit entry for all of them).
function session_cancel(int $id, bool $log = true): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if (!in_array($session['status'], ['planned', 'changed'], true)) {
		return ['ok' => false, 'errors' => ['cancel_state']];
	}
	if (!session_update_row($id, ['status' => 'cancelled'])) {
		return ['ok' => false, 'errors' => ['db']];
	}
	if ($log) {
		audit_log('session_cancelled', 'A session was cancelled.', 'scope ' . scope_require() . ', date ' . $session['session_on']);
	}
	return ['ok' => true];
}

// Puts a cancelled session back to PLANNED. $log works as for session_cancel().
function session_reinstate(int $id, bool $log = true): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($session['status'] !== 'cancelled') {
		return ['ok' => false, 'errors' => ['reinstate_state']];
	}
	if (!session_update_row($id, ['status' => 'planned'])) {
		return ['ok' => false, 'errors' => ['db']];
	}
	if ($log) {
		audit_log('session_reinstated', 'A cancelled session was reinstated.', 'scope ' . scope_require() . ', date ' . $session['session_on']);
	}
	return ['ok' => true];
}

// Cancels or reinstates many sessions at once ($do is 'cancel' or 'reinstate').
// A session that is in the wrong state is skipped, not an error.
// Returns ['done' => n, 'skipped' => n]. One audit entry covers the whole batch.
function sessions_bulk(array $ids, string $do): array {
	$done = 0;
	$skipped = 0;
	foreach (array_slice(array_unique(array_map('intval', $ids)), 0, MAX_SESSIONS_PER_REQUEST) as $id) {
		$result = $do === 'cancel' ? session_cancel($id, false) : session_reinstate($id, false);
		$result['ok'] ? $done++ : $skipped++;
	}
	if ($done > 0) {
		audit_log('sessions_bulk_' . ($do === 'cancel' ? 'cancelled' : 'reinstated'), 'Several sessions were ' . ($do === 'cancel' ? 'cancelled' : 'reinstated') . ' together.', 'scope ' . scope_require() . ', sessions ' . $done);
	}
	return ['done' => $done, 'skipped' => $skipped];
}

// Moves a session to another date inside the same dojo year. The session
// becomes "changed". A cancelled session can't be moved (reinstate it first).
function session_move(int $id, string $new_date): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	if ($session['status'] === 'cancelled') {
		return ['ok' => false, 'errors' => ['move_state']];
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

	if (!session_update_row($id, ['session_on' => $new_date, 'status' => 'changed'])) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('session_moved', 'A session was moved to another date.', 'scope ' . scope_require() . ', from ' . $session['session_on'] . ' to ' . $new_date);
	return ['ok' => true];
}

// Checks and tidies the editable fields of a session: topic, venue and the two
// times. A time is "HH:MM" or empty. Returns ['values' => [...]] or ['errors' => [...]].
//
// The screens SHOW the club's default time and venue in these fields, so a value
// equal to the club default is stored as empty ("use the club settings"). That
// way a later change on the Settings page still reaches the session.
function session_values(array $raw): array {
	$settings = settings_get();
	$values = [
		'topic' => limit_text(trim(sanitize_text_field((string) ($raw['topic'] ?? ''))), 120),
		'venue_name' => limit_text(trim(sanitize_text_field((string) ($raw['venue_name'] ?? ''))), 120),
	];
	if ($values['venue_name'] === (string) $settings['venue_name']) {
		$values['venue_name'] = '';
	}
	foreach (['start_time', 'end_time'] as $key) {
		$time = trim((string) ($raw[$key] ?? ''));
		if ($time !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
			return ['errors' => ['session_time']];
		}
		$values[$key] = $time === (string) $settings[$key] ? '' : $time;
	}
	return ['values' => $values];
}

// Edits a session's topic, times and venue.
function session_update(int $id, array $raw): array {
	$session = session_get($id);
	if ($session === null) {
		return ['ok' => false, 'errors' => ['not_found']];
	}
	$parsed = session_values($raw);
	if (isset($parsed['errors'])) {
		return ['ok' => false, 'errors' => $parsed['errors']];
	}
	if (!session_update_row($id, $parsed['values'])) {
		return ['ok' => false, 'errors' => ['db']];
	}
	audit_log('session_updated', 'A session was edited.', 'scope ' . scope_require() . ', date ' . $session['session_on']);
	return ['ok' => true];
}

// Adds a one-off session on any date inside an active dojo year of the current
// scope (so a Test one-off needs an active Test year). $raw has date, topic,
// start_time, end_time and venue_name. Returns ['ok' => true] or errors.
function session_add_oneoff(array $raw): array {
	$date = trim((string) ($raw['date'] ?? ''));
	if (!date_valid($date)) {
		return ['ok' => false, 'errors' => ['session_date']];
	}
	$parsed = session_values($raw);
	if (isset($parsed['errors'])) {
		return ['ok' => false, 'errors' => $parsed['errors']];
	}
	$year = year_for_date($date);
	if ($year === null) {
		return ['ok' => false, 'errors' => ['oneoff_no_year']];
	}
	if (!session_insert((int) $year['id'], $date, true, $parsed['values'])) {
		return ['ok' => false, 'errors' => ['session_taken']];
	}
	audit_log('session_added', 'A one-off session was added.', 'scope ' . scope_require() . ', date ' . $date);
	return ['ok' => true, 'year_id' => (int) $year['id']];
}

// ---------------------------------------------------------------------------
// Sessions: the shape shown to the club site
// ---------------------------------------------------------------------------

// The statuses the club site may see: all of them. A cancelled session is still
// shown (marked cancelled) so the calendar can say so.
const PUBLIC_SESSION_STATUSES = SESSION_STATUSES;

// A session as the REST API returns it. No ids. A blank time or venue falls
// back to the club settings.
function session_public(array $row): array {
	$settings = settings_get();
	$has_venue = $row['venue_name'] !== '';
	return [
		'date' => $row['session_on'],
		'weekday' => strtolower(date_obj($row['session_on'])->format('l')),
		'status' => $row['status'],
		'oneoff' => (int) $row['is_oneoff'] === 1,
		'start_time' => $row['start_time'] !== '' ? $row['start_time'] : $settings['start_time'],
		'end_time' => $row['end_time'] !== '' ? $row['end_time'] : $settings['end_time'],
		'venue' => $has_venue ? $row['venue_name'] : $settings['venue_name'],
		// The settings' address only belongs to the settings' venue.
		'address' => $has_venue ? '' : $settings['venue_address'],
		'topic' => $row['topic'],
	];
}
