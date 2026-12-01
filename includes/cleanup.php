<?php
// The cleanup job: tidies away what has expired.
//
// It deletes session codes whose night is over, sign-in tokens that have
// expired or sat idle too long, and old counts of failed sign-ins.
//
// IMPORTANT: privacy never depends on this job. Every read already refuses an
// expired code or token (code_lookup() and token_find()), even one still in the
// table. The job only keeps the tables small and stops old rows lingering. So
// it is safe if it runs late, runs twice, or skips a day.
//
// It runs once a day through WordPress's scheduler. WordPress's own trigger
// only fires when someone visits the site, which is rare here, so the host
// should call wp-cron.php on a real schedule (see "Real cron" in
// docs/design.md). The Health panel shows when the job last ran.
//
// This is maintenance across the whole table, so it deliberately does not limit
// itself to one scope (live or test): expired is expired in both.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The name of the scheduled event, and the option that remembers the last run.
const CLEANUP_HOOK = 'dojo_club_cleanup';
const CLEANUP_OPTION = 'dojo_club_cleanup_last';

// Makes sure the daily job is scheduled. Runs on every page load, and does
// nothing once it is scheduled.
function cleanup_schedule(): void {
	if (!wp_next_scheduled(CLEANUP_HOOK)) {
		wp_schedule_event(time() + 300, 'daily', CLEANUP_HOOK);
	}
}
add_action('init', __NAMESPACE__ . '\\cleanup_schedule');

// Does the cleanup. $now is a Unix time (for testing). Returns how many rows
// were deleted: ['codes' => n, 'tokens' => n, 'attempts' => n].
function cleanup_run(?int $now = null): array {
	global $wpdb;
	$now ??= time();
	$now_utc = utc_now($now);

	$codes = codes_table();
	$tokens = tokens_table();
	$attempts = attempts_table();

	$deleted = [
		'codes' => (int) $wpdb->query($wpdb->prepare("DELETE FROM {$codes} WHERE valid_until <= %s", $now_utc)),
		'tokens' => (int) $wpdb->query($wpdb->prepare("DELETE FROM {$tokens} WHERE valid_until <= %s OR idle_until <= %s", $now_utc, $now_utc)),
		// Counts older than the two windows that matter are no use any more.
		'attempts' => (int) $wpdb->query($wpdb->prepare("DELETE FROM {$attempts} WHERE bucket < %d", attempts_bucket($now) - 1)),
	];

	update_option(CLEANUP_OPTION, ['at' => $now_utc] + $deleted, false);
	// Only a run that removed something is worth a line in the audit log.
	if (array_sum($deleted) > 0) {
		audit_log('cleanup_done', 'Expired codes and tokens were tidied away.', 'codes ' . $deleted['codes'] . ', tokens ' . $deleted['tokens'] . ', failed-sign-in counts ' . $deleted['attempts']);
	}
	return $deleted;
}
add_action(CLEANUP_HOOK, static function (): void {
	cleanup_run();
});

// The "Run cleanup now" button on the Settings page.
function handle_cleanup_now(): void {
	if (!current_user_can(CAP_SETTINGS)) {
		wp_die('You are not allowed to do this.', 403);
	}
	check_admin_referer('dojo_club_cleanup_now');
	$deleted = cleanup_run();
	wp_safe_redirect(add_query_arg(['cleaned' => array_sum($deleted)], admin_url('admin.php?page=dojo-club')));
	exit;
}
add_action('admin_post_dojo_club_cleanup_now', __NAMESPACE__ . '\\handle_cleanup_now');
