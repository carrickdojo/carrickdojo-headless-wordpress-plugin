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
const YEAR_STATUSES = ['draft', 'active', 'archived'];
const SESSION_STATUSES = ['draft', 'planned', 'cancelled', 'changed'];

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
  status varchar(10) NOT NULL DEFAULT 'draft',
  PRIMARY KEY  (id),
  UNIQUE KEY scope_name (scope,name)
) {$charset};"
	);

	// One club session. An empty start_time, end_time or venue_name means "use
	// the club settings". UNIQUE KEY scope_session_on: one session per date
	// per scope, so generating a year twice can't create duplicates.
	dbDelta(
		"CREATE TABLE {$sessions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(4) NOT NULL,
  year_id bigint(20) unsigned NOT NULL,
  session_on date NOT NULL,
  start_time varchar(5) NOT NULL DEFAULT '',
  end_time varchar(5) NOT NULL DEFAULT '',
  venue_name varchar(120) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'draft',
  topic varchar(120) NOT NULL DEFAULT '',
  public_message varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY scope_session_on (scope,session_on),
  KEY year_id (year_id)
) {$charset};"
	);
}
