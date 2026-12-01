<?php
// The screens inside wp-admin: a "Dojo Club" menu. This file holds the first
// and last pages; the year and session screens are in admin-years.php and
// admin-sessions.php.
//
//   Settings   the club's basic settings, and the live and test secrets
//   Sessions, Codes, New Year, End Year   (see those files)
//   Audit log  the record of important actions
//
// Each page only shows to people who hold the matching permission (see
// roles.php). The checks are repeated when something is saved, because a
// hidden button is not security: the server must check every request itself.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// Adds the menu. "Settings" is the main page, "Audit log" sits under it.
function admin_menu(): void {
	add_menu_page('Dojo Club', 'Dojo Club', CAP_SETTINGS, 'dojo-club', __NAMESPACE__ . '\\page_settings', 'dashicons-groups', 58);
	add_submenu_page('dojo-club', 'Dojo Club settings', 'Settings', CAP_SETTINGS, 'dojo-club', __NAMESPACE__ . '\\page_settings');
	add_submenu_page('dojo-club', 'Dojo Club sessions', 'Sessions', CAP_SESSIONS, 'dojo-club-sessions', __NAMESPACE__ . '\\page_sessions');
	add_submenu_page('dojo-club', 'Dojo Club codes', 'Codes', CAP_SESSIONS, 'dojo-club-codes', __NAMESPACE__ . '\\page_codes');
	add_submenu_page('dojo-club', 'New dojo year', 'New Year', CAP_YEARS, 'dojo-club-new-year', __NAMESPACE__ . '\\page_new_year');
	add_submenu_page('dojo-club', 'End dojo year', 'End Year', CAP_YEARS, 'dojo-club-end-year', __NAMESPACE__ . '\\page_end_year');
	add_submenu_page('dojo-club', 'Dojo Club audit log', 'Audit log', CAP_AUDIT, 'dojo-club-audit', __NAMESPACE__ . '\\page_audit');
}
add_action('admin_menu', __NAMESPACE__ . '\\admin_menu');

// ---------------------------------------------------------------------------
// Settings: saving
// ---------------------------------------------------------------------------

// Runs when the settings form is sent. WordPress routes it here because the
// form's hidden "action" field is "dojo_club_save_settings".
function handle_save_settings(): void {
	if (!current_user_can(CAP_SETTINGS)) {
		wp_die('You are not allowed to do this.', 403);
	}
	// The "nonce" is a one-time pass inside the form. It proves the form came
	// from this site, not from a trick link on another site.
	check_admin_referer('dojo_club_save_settings');

	$old = settings_get();
	$posted = isset($_POST['dojo']) && is_array($_POST['dojo']) ? wp_unslash($_POST['dojo']) : [];
	$new = settings_sanitize($posted);
	update_option(SETTINGS_OPTION, $new);

	// Record WHICH settings changed, never the values (they can include contact details).
	$changed = [];
	foreach ($new as $key => $value) {
		if ($old[$key] !== $value) {
			$changed[] = $key;
		}
	}
	if ($changed !== []) {
		audit_log('settings_changed', 'The club settings were changed.', 'fields: ' . implode(', ', $changed));
	}

	wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=dojo-club')));
	exit;
}
add_action('admin_post_dojo_club_save_settings', __NAMESPACE__ . '\\handle_save_settings');

// ---------------------------------------------------------------------------
// Settings: the page
// ---------------------------------------------------------------------------

function page_settings(): void {
	if (!current_user_can(CAP_SETTINGS)) {
		wp_die('You are not allowed to see this page.', 403);
	}

	// A regenerate button was pressed. This is handled here (not redirected)
	// so the new secret can be shown once, straight in this response,
	// without being saved anywhere in readable form.
	$new_secret = null;
	if (
		isset($_SERVER['REQUEST_METHOD'], $_POST['dojo_regenerate'])
		&& $_SERVER['REQUEST_METHOD'] === 'POST'
		&& current_user_can(CAP_SECRETS)
	) {
		$scope = sanitize_key(wp_unslash((string) $_POST['dojo_regenerate']));
		if (in_array($scope, SECRET_SCOPES, true)) {
			check_admin_referer('dojo_club_regenerate_' . $scope);
			$plain = secrets_generate($scope);
			audit_log('secret_regenerated', 'The ' . $scope . ' secret was regenerated.');
			$new_secret = ['scope' => $scope, 'plain' => $plain];
		}
	}

	$settings = settings_get();
	$status = secrets_status();
	$self = admin_url('admin.php?page=dojo-club');
	?>
	<div class="wrap">
		<h1>Dojo Club settings</h1>

		<?php if (isset($_GET['saved'])) : ?>
			<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
		<?php endif; ?>

		<?php if (isset($_GET['cleaned'])) : ?>
			<div class="notice notice-success is-dismissible"><p>Cleanup done: <?php echo esc_html((string) absint(wp_unslash((string) $_GET['cleaned']))); ?> expired row(s) removed.</p></div>
		<?php endif; ?>

		<?php if ($new_secret !== null) : ?>
			<div class="notice notice-warning">
				<p><strong>New <?php echo esc_html($new_secret['scope']); ?> secret.</strong> Copy it now into the club site's settings. It is not stored and will not be shown again. The old one has stopped working.</p>
				<p><code style="user-select: all; font-size: 14px;"><?php echo esc_html($new_secret['plain']); ?></code></p>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<input type="hidden" name="action" value="dojo_club_save_settings">
			<?php wp_nonce_field('dojo_club_save_settings'); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="dojo-club-name">Club name</label></th>
					<td><input type="text" id="dojo-club-name" name="dojo[club_name]" value="<?php echo esc_attr($settings['club_name']); ?>" class="regular-text" maxlength="80"></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-weekday">Session day</label></th>
					<td>
						<select id="dojo-weekday" name="dojo[weekday]">
							<?php foreach (WEEKDAYS as $day) : ?>
								<option value="<?php echo esc_attr($day); ?>" <?php selected($settings['weekday'], $day); ?>><?php echo esc_html(ucfirst($day)); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-start">Start time</label></th>
					<td><input type="time" id="dojo-start" name="dojo[start_time]" value="<?php echo esc_attr($settings['start_time']); ?>"> <span class="description">Leave empty if not set.</span></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-end">End time</label></th>
					<td><input type="time" id="dojo-end" name="dojo[end_time]" value="<?php echo esc_attr($settings['end_time']); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-timezone">Timezone</label></th>
					<td>
						<select id="dojo-timezone" name="dojo[timezone]">
							<?php echo wp_timezone_choice($settings['timezone']); // phpcs:ignore WordPress.Security.EscapeOutput -- WordPress builds and escapes this list. ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-venue-name">Venue name</label></th>
					<td><input type="text" id="dojo-venue-name" name="dojo[venue_name]" value="<?php echo esc_attr($settings['venue_name']); ?>" class="regular-text" maxlength="120"></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-venue-address">Venue address</label></th>
					<td><textarea id="dojo-venue-address" name="dojo[venue_address]" rows="3" class="large-text" maxlength="300"><?php echo esc_textarea($settings['venue_address']); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-email">Contact email</label></th>
					<td><input type="email" id="dojo-email" name="dojo[contact_email]" value="<?php echo esc_attr($settings['contact_email']); ?>" class="regular-text" maxlength="120"></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-phone">Contact phone</label></th>
					<td><input type="text" id="dojo-phone" name="dojo[contact_phone]" value="<?php echo esc_attr($settings['contact_phone']); ?>" class="regular-text" maxlength="30"></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-capacity">Capacity</label></th>
					<td><input type="number" id="dojo-capacity" name="dojo[capacity]" value="<?php echo esc_attr((string) $settings['capacity']); ?>" min="1" max="500" class="small-text"> <span class="description">Most ninjas in a session.</span></td>
				</tr>
				<tr>
					<th scope="row"><label for="dojo-ratio">Ninjas per mentor</label></th>
					<td><input type="number" id="dojo-ratio" name="dojo[ratio]" value="<?php echo esc_attr((string) $settings['ratio']); ?>" min="1" max="50" class="small-text"> <span class="description">The lower of capacity and ratio always applies.</span></td>
				</tr>
			</table>

			<?php submit_button('Save settings'); ?>
		</form>

		<?php if (current_user_can(CAP_SECRETS)) : ?>
			<hr>
			<h2>Secrets</h2>
			<p>The club site's server sends one of these in the <code><?php echo esc_html(SECRET_HEADER); ?></code> header. The <strong>live</strong> secret reaches live data and the <strong>test</strong> secret reaches test data only. Only a fingerprint (hash) is stored here, so a secret can be shown just once, when it is made. Regenerating one stops the old one working at once.</p>
			<table class="widefat striped" style="max-width: 640px;">
				<thead><tr><th>Secret</th><th>Status</th><th></th></tr></thead>
				<tbody>
				<?php foreach (SECRET_SCOPES as $scope) : ?>
					<tr>
						<td><strong><?php echo esc_html(ucfirst($scope)); ?></strong></td>
						<td><?php echo $status[$scope] === null ? 'Not set' : 'Set on ' . esc_html($status[$scope]); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url($self); ?>" onsubmit="return confirm('Regenerate the <?php echo esc_js($scope); ?> secret? The old one stops working immediately.');">
								<?php wp_nonce_field('dojo_club_regenerate_' . $scope); ?>
								<button type="submit" name="dojo_regenerate" value="<?php echo esc_attr($scope); ?>" class="button"><?php echo $status[$scope] === null ? 'Generate' : 'Regenerate'; ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<hr>
		<h2>Health</h2>
		<p>Facts about the plugin and the server. Nothing here is secret. <strong>FAIL</strong> means something is broken. <strong>WARN</strong> means it works but needs attention.</p>
		<?php render_health(); ?>

		<?php /* The cleanup job normally runs by itself once a day. This button runs it now. */ ?>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 12px;">
			<input type="hidden" name="action" value="dojo_club_cleanup_now">
			<?php wp_nonce_field('dojo_club_cleanup_now'); ?>
			<button type="submit" class="button">Run cleanup now</button>
			<span class="description">Removes expired session codes and sign-in tokens.</span>
		</form>
	</div>
	<?php
}

// Draws the health list (the checks are in health.php).
function render_health(): void {
	$colours = ['ok' => '#00a32a', 'warn' => '#b26200', 'fail' => '#d63638', 'info' => '#646970'];
	?>
	<table class="widefat striped" style="max-width: 900px;">
		<tbody>
		<?php foreach (health_checks() as $row) : ?>
			<tr>
				<td style="width: 260px;"><?php echo esc_html($row['label']); ?></td>
				<td style="width: 60px; font-weight: 600; color: <?php echo esc_attr($colours[$row['status']] ?? '#646970'); ?>;"><?php echo esc_html(strtoupper($row['status'])); ?></td>
				<td><?php echo esc_html($row['detail']); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

// ---------------------------------------------------------------------------
// Audit log: the page
// ---------------------------------------------------------------------------

function page_audit(): void {
	if (!current_user_can(CAP_AUDIT)) {
		wp_die('You are not allowed to see this page.', 403);
	}

	$verify = audit_verify();
	$entries = audit_entries(100);
	?>
	<div class="wrap">
		<h1>Dojo Club audit log</h1>

		<?php if ($verify['ok']) : ?>
			<div class="notice notice-success inline"><p>Chain check passed: <?php echo esc_html((string) $verify['count']); ?> entries, none changed or removed.</p></div>
		<?php else : ?>
			<div class="notice notice-error inline"><p><strong>Chain check FAILED</strong> at entry <?php echo esc_html((string) $verify['broken_at']); ?>. An entry may have been changed or removed. Tell the Champion and Safeguarding Officer.</p></div>
		<?php endif; ?>

		<p>The latest 100 entries, newest first. Times are in the club's timezone. Summaries show roles, never names. The detail column is private to people who can read this page.</p>

		<table class="widefat striped">
			<thead><tr><th>When</th><th>Role</th><th>What happened</th><th>Private detail</th></tr></thead>
			<tbody>
			<?php if ($entries === []) : ?>
				<tr><td colspan="4">Nothing logged yet.</td></tr>
			<?php endif; ?>
			<?php foreach ($entries as $entry) : ?>
				<?php $when = strtotime($entry['created_at'] . ' UTC'); ?>
				<tr>
					<td><?php echo esc_html($when === false ? $entry['created_at'] : wp_date('Y-m-d H:i', $when, new \DateTimeZone((string) settings_value('timezone')))); ?></td>
					<td><?php echo esc_html($entry['role']); ?></td>
					<td><?php echo esc_html($entry['summary']); ?></td>
					<td><?php echo esc_html($entry['detail']); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}
