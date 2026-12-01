<?php
// The club's database tables (other than the audit log, which is in audit.php).
//
// So far: dojo years and sessions. Each table is created WITH its indexes (see
// "Data and performance rules" in docs/design.md), and every row carries a
// "scope" (live or test). The columns are explained in docs/data.md.
//
// The tables are created or updated by dbDelta, WordPress's own tool for this,
// which only adds what is missing. It is picky about the layout of the SQL
// below: one column per line, two spaces after PRIMARY KEY, and "KEY" lines
// written as shown. Don't tidy that formatting.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// What a dojo year or a session can be.
// A year is "active" until it is ended on the End Year screen, then "archived".
// A session is "planned" when it is created, then "cancelled" or "changed" (moved).
// (There are no drafts: a year and its sessions are live as soon as they exist.)
const YEAR_STATUSES = ['active', 'archived'];
const SESSION_STATUSES = ['planned', 'cancelled', 'changed'];

// Table names. WordPress adds its own prefix (usually "wp_").
function years_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'dojo_years';
}

function sessions_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'dojo_sessions';
}

// Creates the tables, or adds anything missing. Safe to run many times.
function tables_install(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();
	$years = years_table();
	$sessions = sessions_table();

	// A dojo year, such as "2026-27". "halves" and "breaks" are lists held as
	// JSON text, used only to show the year and to generate its sessions.
	// UNIQUE KEY scope_name: the same name can exist once live and once test.
	dbDelta(
		"CREATE TABLE {$years} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(4) NOT NULL,
  name varchar(20) NOT NULL,
  starts_on date NOT NULL,
  ends_on date NOT NULL,
  halves text NOT NULL,
  breaks text NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'active',
  PRIMARY KEY  (id),
  UNIQUE KEY scope_name (scope,name)
) {$charset};"
	);

	// One club session. An empty start_time, end_time or venue_name means "use
	// the club settings". is_oneoff is 1 for a session added by hand outside the
	// normal club weekday (it is never copied into the next year).
	// UNIQUE KEY scope_session_on: one session per date per scope, so
	// generating a year twice can't create duplicates.
	dbDelta(
		"CREATE TABLE {$sessions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(4) NOT NULL,
  year_id bigint(20) unsigned NOT NULL,
  session_on date NOT NULL,
  start_time varchar(5) NOT NULL DEFAULT '',
  end_time varchar(5) NOT NULL DEFAULT '',
  venue_name varchar(120) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'planned',
  topic varchar(120) NOT NULL DEFAULT '',
  is_oneoff tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY scope_session_on (scope,session_on),
  KEY year_id (year_id)
) {$charset};"
	);

	// Clean-up for schema version 4. dbDelta only ever ADDS things, so what it
	// can't do is done here, and each step is safe to run again:
	//  - the public message column was removed from sessions;
	//  - years and sessions no longer have a "draft" status (drafts, which only
	//    ever held test data, become live).
	if ($wpdb->get_var("SHOW COLUMNS FROM {$sessions} LIKE 'public_message'") !== null) {
		$wpdb->query("ALTER TABLE {$sessions} DROP COLUMN public_message");
	}
	$wpdb->query("UPDATE {$sessions} SET status = 'planned' WHERE status = 'draft'");
	$wpdb->query("UPDATE {$years} SET status = 'active' WHERE status = 'draft'");
}
