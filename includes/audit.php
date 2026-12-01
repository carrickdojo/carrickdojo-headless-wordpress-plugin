<?php
// The audit log: a written record of important actions (for example "the
// live secret was regenerated"), so that anyone holding powerful access, the
// Webmaster included, can be held to account.
//
// Each entry has:
//   - a SUMMARY: a plain sentence that never names a person, only the role;
//   - a private DETAIL: who exactly did it (shown only to people with the
//     "view audit" permission).
//
// Tamper-evident: every entry stores a "hash" (a scrambled fingerprint) of
// itself plus the previous entry's hash, like links in a chain. If anyone
// edits or deletes an old entry, the chain no longer adds up, and
// audit_verify() reports where it broke. This doesn't PREVENT changes by
// someone with database access, but it stops them going unnoticed.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The very first entry has no previous entry, so it uses 64 zeros instead.
const AUDIT_GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

// The name of the audit table. WordPress adds its own prefix (usually "wp_").
function audit_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'dojo_audit';
}

// Creates the table, or updates it if its layout changed. dbDelta is
// WordPress's tool for this, and it is picky about the layout of the text
// below (two spaces after PRIMARY KEY, one column per line).
function audit_install_table(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table = audit_table();
	$charset = $wpdb->get_charset_collate();

	dbDelta(
		"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  event varchar(64) NOT NULL,
  role varchar(100) NOT NULL,
  summary varchar(255) NOT NULL,
  detail text NOT NULL,
  prev_hash char(64) NOT NULL,
  entry_hash char(64) NOT NULL,
  PRIMARY KEY  (id)
) {$charset};"
	);
}

// Which role the signed-in person is acting as, for the public summary.
// Shows role names only (never a person's name). No signed-in person means
// the plugin did it by itself ("system").
function audit_actor_role(): string {
	$user = wp_get_current_user();
	if (!$user->exists()) {
		return 'system';
	}
	$names = [];
	foreach ($user->roles as $slug) {
		if (isset(DOJO_ROLES[$slug])) {
			$names[] = DOJO_ROLES[$slug]['label'];
		} elseif ($slug === 'administrator') {
			$names[] = 'Administrator';
		}
	}
	return $names === [] ? 'other' : implode(', ', $names);
}

// Adds one entry to the log.
//   $event   a short code such as "secret_regenerated"
//   $summary one plain sentence for the public summary: no names, no secrets
//   $detail  extra private detail (who did it is added automatically)
// Never put a secret, code or password in any of these.
function audit_log(string $event, string $summary, string $detail = ''): void {
	global $wpdb;
	$table = audit_table();

	// A database "lock" makes sure two entries made at the same moment can't
	// both claim the same previous entry, which would break the chain.
	$lock_name = 'dojo_club_audit';
	$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name));

	$prev = $wpdb->get_var("SELECT entry_hash FROM {$table} ORDER BY id DESC LIMIT 1");
	if (!is_string($prev) || $prev === '') {
		$prev = AUDIT_GENESIS;
	}

	$user = wp_get_current_user();
	$who = $user->exists() ? 'user #' . $user->ID . ' (' . $user->user_login . ')' : 'no signed-in user';
	$full_detail = $detail === '' ? $who : $who . '; ' . $detail;

	$created = gmdate('Y-m-d H:i:s'); // Stored in UTC, shown in the club's timezone.
	$role = limit_text(audit_actor_role(), 100);
	$event = limit_text($event, 64);
	$summary = limit_text($summary, 255);

	$wpdb->insert(
		$table,
		[
			'created_at' => $created,
			'event' => $event,
			'role' => $role,
			'summary' => $summary,
			'detail' => $full_detail,
			'prev_hash' => $prev,
			'entry_hash' => audit_hash($prev, $created, $event, $role, $summary, $full_detail),
		],
		['%s', '%s', '%s', '%s', '%s', '%s', '%s']
	);

	$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
}

// The fingerprint of one entry: the previous fingerprint plus all the entry's
// own fields, scrambled together with SHA-256. The "|" divides the fields.
function audit_hash(string $prev, string $created, string $event, string $role, string $summary, string $detail): string {
	return hash('sha256', implode('|', [$prev, $created, $event, $role, $summary, $detail]));
}

// Returns the latest entries, newest first.
function audit_entries(int $limit = 100): array {
	global $wpdb;
	$table = audit_table();
	$rows = $wpdb->get_results(
		$wpdb->prepare("SELECT id, created_at, role, summary, detail FROM {$table} ORDER BY id DESC LIMIT %d", $limit),
		ARRAY_A
	);
	return is_array($rows) ? $rows : [];
}

// Walks the whole log from the first entry and checks the chain.
// Returns ['ok' => bool, 'count' => number of entries, 'broken_at' => id or null].
function audit_verify(): array {
	global $wpdb;
	$table = audit_table();
	$rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A);
	if (!is_array($rows)) {
		return ['ok' => true, 'count' => 0, 'broken_at' => null];
	}

	$prev = AUDIT_GENESIS;
	foreach ($rows as $row) {
		$expected = audit_hash($prev, $row['created_at'], $row['event'], $row['role'], $row['summary'], $row['detail']);
		// The link is good only if the entry points at the previous entry's
		// fingerprint AND its own fingerprint matches its content.
		if ($row['prev_hash'] !== $prev || $row['entry_hash'] !== $expected) {
			return ['ok' => false, 'count' => count($rows), 'broken_at' => (int) $row['id']];
		}
		$prev = $row['entry_hash'];
	}
	return ['ok' => true, 'count' => count($rows), 'broken_at' => null];
}
