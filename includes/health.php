<?php
// The health check: a list of facts about the plugin and the server it runs
// on, shown at the bottom of Dojo Club > Settings.
//
// Why it exists: the club's database can't be easily looked at, so this is how
// we know the tables were really created (with their indexes), and what the
// host provides (database version, locks, object cache, cron).
//
// It only READS. It shows no secrets and no personal data. Each row has:
//   label   what was checked
//   status  "ok" (good), "warn" (works but needs attention), "fail" (broken)
//           or "info" (just a fact)
//   detail  a short explanation

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// Makes one row of the health list.
function health_row(string $label, string $status, string $detail): array {
	return ['label' => $label, 'status' => $status, 'detail' => $detail];
}

// True if a table with this exact name exists.
// esc_like makes the "_" in the name match only a real "_" (in a LIKE query,
// "_" would otherwise mean "any one character").
function health_table_exists(string $table): bool {
	global $wpdb;
	$found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
	return $found === $table;
}

// True if the table has an index of this name. If $unique is true, the index
// must also be a UNIQUE one (the kind that refuses duplicates).
function health_index_ok(string $table, string $index, bool $unique): bool {
	global $wpdb;
	$rows = $wpdb->get_results($wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name = %s", $index), ARRAY_A);
	if (!is_array($rows) || $rows === []) {
		return false;
	}
	// "Non_unique" is 0 for a unique index and 1 for an ordinary one.
	return !$unique || (string) $rows[0]['Non_unique'] === '0';
}

// True if the table has a column of this name.
function health_column_exists(string $table, string $column): bool {
	global $wpdb;
	return $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", $wpdb->esc_like($column))) !== null;
}

// The rows about the second step: is the encryption available, are the site's
// salts set properly, and have the four roles set it up? Numbers only, never names.
function health_second_step_rows(): array {
	$rows = [];

	// libsodium encrypts the secrets. It ships with PHP 8.3, so this is a safety net.
	$rows[] = function_exists('sodium_crypto_secretbox')
		? health_row('Second step: encryption', 'ok', 'libsodium is available.')
		: health_row('Second step: encryption', 'fail', 'libsodium is missing, so the second step can\'t keep secrets safely. Ask the host to enable the PHP "sodium" extension.');

	// The host's PHP may be a 32-bit build (whole numbers stop at about 2
	// billion). The plugin avoids 64-bit numbers, so this is information only.
	$rows[] = PHP_INT_SIZE === 4
		? health_row('PHP word size', 'info', '32-bit PHP. Whole numbers stop at about 2 billion, so the plugin avoids 64-bit numbers and pack() formats J, P, q and Q.')
		: health_row('PHP word size', 'info', '64-bit PHP.');

	// The secrets are encrypted with a key made from the WordPress salts. They
	// should be set in wp-config.php (long, unique, and not the sample text).
	// If they are missing there, WordPress keeps them in the database and a
	// database leak would reveal the key too.
	$weak = [];
	foreach (['AUTH_KEY', 'AUTH_SALT'] as $name) {
		$value = defined($name) ? (string) constant($name) : '';
		if (strlen($value) < 32 || str_contains($value, 'put your unique phrase here')) {
			$weak[] = $name;
		}
	}
	$rows[] = $weak === []
		? health_row('Site keys (salts)', 'ok', 'AUTH_KEY and AUTH_SALT are set in wp-config.php. Don\'t change them without telling the staff: second-step secrets would stop working (recovery codes still would).')
		: health_row('Site keys (salts)', 'warn', 'Not set properly in wp-config.php: ' . implode(', ', $weak) . '. Set long random values there (WordPress publishes a generator).');

	$counts = second_step_counts();
	if ($counts['required'] === 0) {
		$rows[] = health_row('Second step: staff', 'info', 'Nobody holds the Safeguarding Officer, Champion, Webmaster or Technical Mentor role yet.');
	} elseif ($counts['unreadable'] > 0) {
		$rows[] = health_row('Second step: staff', 'warn', $counts['unreadable'] . ' second step(s) can\'t be read (the site\'s keys probably changed). Those people sign in with a recovery code and set up again, or someone resets theirs.');
	} elseif ($counts['on'] < $counts['required']) {
		$rows[] = health_row('Second step: staff', 'warn', $counts['on'] . ' of ' . $counts['required'] . ' people in the four roles have set one up. This is only a warning for now: nobody is blocked.');
	} else {
		$rows[] = health_row('Second step: staff', 'ok', 'All ' . $counts['required'] . ' people in the four roles have one.');
	}
	return $rows;
}

// One row about the daily cleanup job. Expired codes and tokens are refused on
// every read whether or not this job runs, so a stalled job is only "warn".
function health_cleanup_row(): array {
	$label = 'Cleanup job';
	$next = wp_next_scheduled(CLEANUP_HOOK);
	$last = get_option(CLEANUP_OPTION);
	$last_text = is_array($last) && isset($last['at'])
		? 'Last run ' . $last['at'] . ' UTC (removed ' . (int) ($last['codes'] ?? 0) . ' codes, ' . (int) ($last['tokens'] ?? 0) . ' tokens).'
		: 'Has not run yet.';

	if ($next === false) {
		return health_row($label, 'warn', 'Not scheduled yet. It is scheduled on the next page load. ' . $last_text);
	}
	// More than two days past its time means nothing is triggering WordPress's scheduler.
	if ($next < time() - 2 * DAY_IN_SECONDS) {
		return health_row($label, 'warn', 'Overdue: nothing is triggering the scheduler. Codes and tokens are still refused after they expire, but old rows are not tidied. Ask the host to call wp-cron.php on a schedule, or use Run cleanup now. ' . $last_text);
	}
	return health_row($label, 'ok', 'Scheduled daily. ' . $last_text);
}

// Runs every check and returns the list of rows.
function health_checks(): array {
	global $wpdb;
	$rows = [];

	// Versions.
	$rows[] = health_row('Plugin version', 'info', VERSION);
	$rows[] = health_row('PHP version', 'info', PHP_VERSION);
	$rows[] = health_row('WordPress version', 'info', get_bloginfo('version'));

	// Has the database been brought up to this plugin's version?
	$saved = get_option(SCHEMA_OPTION);
	$rows[] = $saved === SCHEMA_VERSION
		? health_row('Schema version', 'ok', 'Up to date (' . SCHEMA_VERSION . ').')
		: health_row('Schema version', 'fail', 'Saved: ' . (is_string($saved) ? $saved : 'none') . '. Expected: ' . SCHEMA_VERSION . '. Load any admin page, or re-activate the plugin.');

	// The tables: each must exist, and the indexes the design depends on must exist.
	// (Table name => its indexes, with true meaning "must be unique".)
	$tables = [
		audit_table() => [],
		years_table() => ['scope_name' => true],
		sessions_table() => ['scope_session_on' => true, 'year_id' => false],
		codes_table() => ['scope_hash' => true, 'session_id' => false, 'valid_until' => false],
		tokens_table() => ['token_hash' => true, 'valid_until' => false],
		attempts_table() => ['scope_bucket' => true],
	];
	// Columns that must exist, and old columns that must be gone (dbDelta adds
	// columns but never removes them, so schema 4 drops the old one itself).
	$must_have = [sessions_table() => ['is_oneoff']];
	$must_lack = [sessions_table() => ['public_message']];
	foreach ($tables as $table => $indexes) {
		$label = 'Table ' . $table;
		if (!health_table_exists($table)) {
			$rows[] = health_row($label, 'fail', 'MISSING. The table was not created.');
			continue;
		}
		$missing = [];
		foreach ($indexes as $index => $unique) {
			if (!health_index_ok($table, $index, $unique)) {
				$missing[] = $index;
			}
		}
		$problems = [];
		if ($missing !== []) {
			$problems[] = 'indexes missing: ' . implode(', ', $missing);
		}
		foreach ($must_have[$table] ?? [] as $column) {
			if (!health_column_exists($table, $column)) {
				$problems[] = 'column missing: ' . $column;
			}
		}
		foreach ($must_lack[$table] ?? [] as $column) {
			if (health_column_exists($table, $column)) {
				$problems[] = 'old column still there: ' . $column;
			}
		}
		$count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
		$rows[] = $problems === []
			? health_row($label, 'ok', 'Exists, indexes and columns present, ' . $count . ' row(s).')
			: health_row($label, 'fail', 'Exists, but ' . implode('; ', $problems) . '.');
	}

	// The database server.
	$rows[] = health_row('Database server', 'info', (string) $wpdb->db_server_info());

	// Can we take a database lock? The audit log uses one so two entries made
	// at the same moment can't both claim the same place in the chain.
	$locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 1)', 'dojo_club_health'));
	if ((string) $locked === '1') {
		$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', 'dojo_club_health'));
		$rows[] = health_row('Database locks (GET_LOCK)', 'ok', 'Work.');
	} else {
		$rows[] = health_row('Database locks (GET_LOCK)', 'warn', 'Not available. The audit log still works, but two entries made at the same instant could break the chain check.');
	}

	// The web addresses of the REST API.
	$rows[] = rest_get_url_prefix() === 'json'
		? health_row('REST prefix', 'ok', '/json')
		: health_row('REST prefix', 'fail', 'Is "' . rest_get_url_prefix() . '", not "json".');
	$rows[] = get_option('permalink_structure') !== ''
		? health_row('Permalinks', 'ok', 'Pretty permalinks are on, so /json/... addresses work.')
		: health_row('Permalinks', 'warn', 'Set to "Plain". Use ?rest_route=/dojo/v1/... or choose another structure in Settings > Permalinks.');

	// The secrets: set or not (never their values).
	foreach (secrets_status() as $scope => $set_on) {
		$rows[] = $set_on === null
			? health_row('Secret: ' . $scope, 'warn', 'Not set yet.')
			: health_row('Secret: ' . $scope, 'ok', 'Set on ' . $set_on . '.');
	}

	// The cleanup job: scheduled, and has it run lately?
	$rows[] = health_cleanup_row();

	// The second step for staff.
	$rows = array_merge($rows, health_second_step_rows());

	// Caching and scheduled jobs: facts that decide how we build later phases.
	$rows[] = wp_using_ext_object_cache()
		? health_row('Object cache', 'ok', 'A persistent object cache is in use.')
		: health_row('Object cache', 'info', 'None. That is fine at this size.');
	$rows[] = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON
		? health_row('WP-cron', 'ok', 'Off, so a real scheduled job is expected to call wp-cron.php.')
		: health_row('WP-cron', 'info', 'On: it only runs when someone visits the site. Set up real cron before the cleanup job is built.');

	return $rows;
}
