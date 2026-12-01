<?php
// Runs when the plugin is DELETED from the Plugins page (not when it is only
// deactivated). It removes everything the plugin saved: its settings, its
// secrets, its roles and its audit table.
//
// This file runs on its own, without the rest of the plugin loaded, so the
// names below are written out in full. Keep them in step with the plugin:
// settings.php, secrets.php, roles.php, audit.php and dojo-club.php.

declare(strict_types=1);

// WordPress sets this only when it is really uninstalling the plugin.
if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

global $wpdb;

// The saved options.
foreach (['dojo_club_settings', 'dojo_club_secrets', 'dojo_club_schema_version', 'dojo_club_flush_rewrites', 'dojo_club_cleanup_last'] as $option) {
	delete_option($option);
}

// The roles. Anyone holding one loses it.
foreach (['dojo_champion', 'dojo_safeguarding_officer', 'dojo_technical_mentor', 'dojo_mentor', 'dojo_volunteer', 'dojo_committee', 'dojo_webmaster'] as $role) {
	remove_role($role);
}

// The permissions given to the built-in Administrator role.
$administrator = get_role('administrator');
if ($administrator !== null) {
	foreach (['dojo_manage_settings', 'dojo_manage_secrets', 'dojo_view_audit', 'dojo_manage_years', 'dojo_manage_sessions', 'dojo_reset_second_step'] as $cap) {
		$administrator->remove_cap($cap);
	}
}

// The second-step data kept in each person's user meta (secret, recovery
// codes, lock). The "true" at the end deletes it for every user at once.
foreach (['dojo_totp_secret', 'dojo_totp_pending', 'dojo_totp_last', 'dojo_totp_lock', 'dojo_totp_recovery', 'dojo_totp_notice'] as $meta_key) {
	delete_metadata('user', 0, $meta_key, '', true);
}

// The daily cleanup job.
wp_clear_scheduled_hook('dojo_club_cleanup');

// The tables: audit log, dojo years, sessions, codes, tokens and failed sign-in counts.
foreach (['dojo_audit', 'dojo_years', 'dojo_sessions', 'dojo_codes', 'dojo_tokens', 'dojo_attempts'] as $table) {
	$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $table);
}
