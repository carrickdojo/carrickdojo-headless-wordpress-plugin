<?php
/**
 * Plugin Name:       Dojo Club
 * Description:       BEFORE ACTIVATING: make sure you know the administrator password. This plugin closes hosting magic-login links, so wp-login.php is the only way in. Runs a CoderDojo club: sessions, polls, quizzes, personas, library, members and more. Built and tested by CarrickDojo for any dojo.
 * Version:           1.14.0-dev
 * Requires at least: 6.8
 * Requires PHP:      8.3
 * Author:            CarrickDojo
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

// This file is the plugin's front door. WordPress reads the header above to
// find the plugin, then runs this file when the plugin is active. It loads the
// other files, and does the set-up that must happen when the plugin is
// activated or updated. (WordPress itself refuses to activate the plugin on a
// PHP or WordPress version older than the header says.)

declare(strict_types=1);

// A namespace puts our names in their own box, so they can't clash with
// WordPress or other plugins.
namespace DojoClub;

// Stop the file being run directly, outside WordPress.
if (!defined('ABSPATH')) {
	exit;
}

// The plugin's version number, for use in code. Keep in step with the header.
const VERSION = '1.14.0-dev';

// Bump this whenever the database tables or the roles change. On the next page
// load, the plugin sees the saved number is older and brings them up to date.
const SCHEMA_VERSION = '6';

// Where the saved schema number lives, and the flag that asks for the web
// addresses (rewrite rules) to be rebuilt once.
const SCHEMA_OPTION = 'dojo_club_schema_version';
const FLUSH_OPTION = 'dojo_club_flush_rewrites';

// Load the rest of the plugin. Each file is explained at its top.
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/words.php';
require_once __DIR__ . '/includes/secrets.php';
require_once __DIR__ . '/includes/scope.php';
require_once __DIR__ . '/includes/roles.php';
require_once __DIR__ . '/includes/audit.php';
require_once __DIR__ . '/includes/totp.php';
require_once __DIR__ . '/includes/second-step.php';
require_once __DIR__ . '/includes/tables.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/years.php';
require_once __DIR__ . '/includes/codes.php';
require_once __DIR__ . '/includes/access.php';
require_once __DIR__ . '/includes/cleanup.php';
require_once __DIR__ . '/includes/rest-sessions.php';
require_once __DIR__ . '/includes/rest-access.php';
require_once __DIR__ . '/includes/second-step-login.php';
require_once __DIR__ . '/includes/hardening.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/admin-years.php';
require_once __DIR__ . '/includes/admin-sessions.php';
require_once __DIR__ . '/includes/admin-codes.php';
require_once __DIR__ . '/includes/admin-second-step.php';

// Runs once, when someone clicks "Activate" on the Plugins page.
function activate(): void {
	upgrade_schema();
	// The /json address prefix can only take effect after the web addresses
	// are rebuilt. That is done on the next page load (see maybe_flush_rewrites).
	update_option(FLUSH_OPTION, '1', false);
	audit_log('plugin_activated', 'The plugin was activated.', 'version ' . VERSION);
}
register_activation_hook(__FILE__, __NAMESPACE__ . '\\activate');

// Runs when the plugin is deactivated: stop the daily cleanup job.
function deactivate(): void {
	wp_clear_scheduled_hook(CLEANUP_HOOK);
}
register_deactivation_hook(__FILE__, __NAMESPACE__ . '\\deactivate');

// Creates or updates the database tables and the roles. Safe to run many times.
function upgrade_schema(): void {
	audit_install_table();
	tables_install();
	roles_sync();
	update_option(SCHEMA_OPTION, SCHEMA_VERSION, false);
}

// Runs on every page load. If the saved schema number is older than this
// plugin's, bring the table and roles up to date. This covers updating the
// plugin files without re-activating it.
function maybe_upgrade(): void {
	if (get_option(SCHEMA_OPTION) !== SCHEMA_VERSION) {
		upgrade_schema();
	}
}
add_action('init', __NAMESPACE__ . '\\maybe_upgrade', 5);

// Rebuilds WordPress's web addresses once, if the activation asked for it.
// Late in "init", so every rule (including our /json prefix) is registered.
function maybe_flush_rewrites(): void {
	if (get_option(FLUSH_OPTION) === '1') {
		delete_option(FLUSH_OPTION);
		flush_rewrite_rules();
	}
}
add_action('init', __NAMESPACE__ . '\\maybe_flush_rewrites', 99);
