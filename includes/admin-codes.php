<?php
// The "Codes" screen in wp-admin: make session codes for the coming sessions,
// print them, and delete them. The logic is in codes.php.
//
// The codes are shown ONCE, on a printable sheet that is the answer to the
// "Make codes" button itself. They are not saved anywhere in readable form, so
// the sheet can't be opened again: make more, or delete the session's codes
// and make new ones. The screen only ever shows HOW MANY codes exist.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// Checks the permission and the nonce, then returns the scope.
function codes_guard(string $nonce_action): string {
	if (!current_user_can(CAP_SESSIONS)) {
		wp_die('You are not allowed to do this.', 403);
	}
	check_admin_referer($nonce_action);
	return admin_scope();
}

// "Make codes and print": makes the codes and answers with the printable sheet.
function handle_codes_make(): void {
	$scope = codes_guard('dojo_club_codes_make');
	$result = codes_generate(
		(int) posted('session_id'),
		['member' => (int) posted('member'), 'mentor' => (int) posted('mentor'), 'screen' => (int) posted('screen')]
	);
	if (!$result['ok']) {
		admin_back('dojo-club-codes', $scope, implode(',', $result['errors']));
	}
	render_codes_sheet($result['session'], $result['codes'], $scope);
}
add_action('admin_post_dojo_club_codes_make', __NAMESPACE__ . '\\handle_codes_make');

// "Delete codes": every code of the session stops working.
function handle_codes_delete(): void {
	$scope = codes_guard('dojo_club_codes_delete');
	$deleted = codes_delete((int) posted('session_id'));
	admin_back('dojo-club-codes', $scope, 'codes_deleted', ['a' => $deleted]);
}
add_action('admin_post_dojo_club_codes_delete', __NAMESPACE__ . '\\handle_codes_delete');

// The printable sheet: one card per code. This is a whole page of its own, sent
// straight back (no redirect, nothing saved), and then the request ends.
function render_codes_sheet(array $session, array $codes, string $scope): never {
	nocache_headers();
	header('Content-Type: text/html; charset=utf-8');
	header('X-Robots-Tag: noindex, nofollow');

	$club = (string) settings_value('club_name');
	$date = date_obj($session['session_on'])->format('l j F Y');
	$labels = ['member' => 'Member', 'mentor' => 'Mentor', 'screen' => 'Screen'];
	$back = admin_url_for('dojo-club-codes', $scope);
	?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="robots" content="noindex, nofollow">
	<title>Session codes</title>
	<style>
		body { font-family: system-ui, sans-serif; margin: 24px; color: #111; }
		.cards { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
		.card { border: 2px dashed #888; border-radius: 8px; padding: 14px; text-align: center; break-inside: avoid; }
		.kind { font-size: 13px; text-transform: uppercase; letter-spacing: 1px; color: #555; }
		.code { font-size: 22px; font-weight: 700; margin: 10px 0; word-break: break-word; font-family: ui-monospace, monospace; }
		.small { font-size: 12px; color: #555; }
		.warn { background: #fff4d6; border: 1px solid #e0b400; padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; }
		h2 { margin: 24px 0 8px; }
		@media print { .noprint { display: none; } body { margin: 8mm; } }
	</style>
</head>
<body>
	<div class="noprint">
		<div class="warn"><strong>Keep this page private.</strong> The codes are not saved anywhere, so this page cannot be shown again. Print it now, then close it. They work on <?php echo esc_html($date); ?> only.</div>
		<p><button type="button" onclick="window.print()">Print</button> &nbsp; <a href="<?php echo esc_url($back); ?>">Back to Codes</a></p>
	</div>
	<h1><?php echo esc_html($club); ?>: codes for <?php echo esc_html($date); ?></h1>
	<?php foreach ($codes as $kind => $list) : ?>
		<h2><?php echo esc_html($labels[$kind] ?? $kind); ?> codes (<?php echo esc_html((string) count($list)); ?>)</h2>
		<div class="cards">
			<?php foreach ($list as $code) : ?>
				<div class="card">
					<div class="kind"><?php echo esc_html($labels[$kind] ?? $kind); ?></div>
					<div class="code"><?php echo esc_html($code); ?></div>
					<div class="small"><?php echo esc_html($club); ?><br><?php echo esc_html(date_obj($session['session_on'])->format('D j M Y')); ?> only</div>
				</div>
			<?php endforeach; ?>
		</div>
	<?php endforeach; ?>
</body>
</html>
	<?php
	exit;
}

// The screen: the next few sessions, how many codes each has, and the buttons.
function page_codes(): void {
	if (!current_user_can(CAP_SESSIONS)) {
		wp_die('You are not allowed to see this page.', 403);
	}
	$scope = admin_scope();
	$sessions = sessions_upcoming(12);
	$settings = settings_get();
	// Sensible starting numbers: as many member codes as the capacity, and enough
	// mentors for the ratio, plus one screen.
	$default_members = (int) $settings['capacity'];
	$default_mentors = max(1, (int) ceil($default_members / max(1, (int) $settings['ratio'])));
	?>
	<div class="wrap">
		<h1>Codes</h1>
		<?php render_notice(); ?>
		<?php render_scope_switch('dojo-club-codes', $scope); ?>

		<p>Session codes let members, mentors and screens sign in for one session. <strong>Make codes and print</strong> makes new ones and shows them <strong>once</strong>, on a page you print. They work on the session's day only, and are removed afterwards. Making more does not stop the earlier codes: to start again, delete the session's codes first.</p>

		<table class="widefat striped">
			<thead><tr><th>Session</th><th>Codes made</th><th>Make codes</th><th></th></tr></thead>
			<tbody>
			<?php if ($sessions === []) : ?>
				<tr><td colspan="4">No upcoming sessions in <?php echo esc_html($scope); ?> data.</td></tr>
			<?php endif; ?>
			<?php foreach ($sessions as $session) : ?>
				<?php $counts = codes_counts((int) $session['id']); ?>
				<tr>
					<td><strong><?php echo esc_html(date_obj($session['session_on'])->format('D j M Y')); ?></strong></td>
					<td>
						<?php
						$parts = [];
						foreach ($counts as $kind => $total) {
							$parts[] = $total . ' ' . $kind;
						}
						echo esc_html($parts === [] ? 'none' : implode(', ', $parts));
						?>
					</td>
					<td>
						<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
							<input type="hidden" name="action" value="dojo_club_codes_make">
							<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
							<input type="hidden" name="session_id" value="<?php echo esc_attr((string) $session['id']); ?>">
							<?php wp_nonce_field('dojo_club_codes_make'); ?>
							<label>Members <input type="number" name="member" value="<?php echo esc_attr((string) $default_members); ?>" min="0" max="<?php echo esc_attr((string) CODE_MAX['member']); ?>" style="width: 70px;"></label>
							<label>Mentors <input type="number" name="mentor" value="<?php echo esc_attr((string) $default_mentors); ?>" min="0" max="<?php echo esc_attr((string) CODE_MAX['mentor']); ?>" style="width: 60px;"></label>
							<label>Screens <input type="number" name="screen" value="1" min="0" max="<?php echo esc_attr((string) CODE_MAX['screen']); ?>" style="width: 60px;"></label>
							<button type="submit" class="button button-primary">Make codes and print</button>
						</form>
					</td>
					<td>
						<?php if ($counts !== []) : ?>
							<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Delete all codes for this session? They stop working at once.');">
								<input type="hidden" name="action" value="dojo_club_codes_delete">
								<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
								<input type="hidden" name="session_id" value="<?php echo esc_attr((string) $session['id']); ?>">
								<?php wp_nonce_field('dojo_club_codes_delete'); ?>
								<button type="submit" class="button">Delete codes</button>
							</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}
