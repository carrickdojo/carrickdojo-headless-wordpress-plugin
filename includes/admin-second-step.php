<?php
// The "Second step" screen in wp-admin (under Users, or Profile for people who
// can't manage users). Every signed-in person can set up, check, and turn off
// their OWN second step here. People holding the reset permission also see a
// list for resetting someone else's.
//
// The screen:
//   second step OFF   a secret to add to an authenticator app (as text and as an
//                     otpauth:// link; there is deliberately no QR code, because
//                     drawing one needs a library, and that is more code to trust),
//                     and a box for the first code
//   second step ON    "Check a code", "New recovery codes", "Turn off"
//   reset list        for CAP_SECOND_STEP_RESET only
//
// The rules and storage are in second-step.php. As in the other screens, every
// button is checked again on the server (nonce and permission): a hidden
// button is not security.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

const SECOND_STEP_PAGE = 'dojo-club-second-step';

// The address of the screen, with optional extra query values. WordPress puts a
// "Users" page under users.php for people who can edit users, and under
// profile.php for everyone else. We do the same test, so the address matches.
function second_step_url(array $args = []): string {
	$base = current_user_can('edit_users') ? 'users.php' : 'profile.php';
	return add_query_arg(array_merge(['page' => SECOND_STEP_PAGE], $args), admin_url($base));
}

function second_step_menu(): void {
	// "read" is the one permission every signed-in person has.
	add_users_page('Second step', 'Second step', 'read', SECOND_STEP_PAGE, __NAMESPACE__ . '\\page_second_step');
}
add_action('admin_menu', __NAMESPACE__ . '\\second_step_menu');

// ---------------------------------------------------------------------------
// Messages
// ---------------------------------------------------------------------------

// The sentence for a "msg" code in the address, and whether it is good news.
// Failed codes reuse the sentences from second-step.php.
function second_step_screen_message(string $code, int $wait): ?array {
	$own = [
		'check_ok' => [true, 'Correct. Your authenticator app and this site agree, so signing in will work. This check did not use the code up.'],
		'check_fast' => [true, 'Correct, but your device\'s clock looks about 30 seconds fast. It works for now. Set your device to automatic time so it keeps working.'],
		'check_slow' => [true, 'Correct, but your device\'s clock looks about 30 seconds slow. It works for now. Set your device to automatic time so it keeps working.'],
		'disabled' => [true, 'Your second step is turned off. You can set it up again at any time.'],
		'restarted' => [true, 'A new secret was made. If you had added the old one to an app, remove it and add this one.'],
		'reset_done' => [true, 'That second step was reset. The person sets it up again on this screen the next time they visit.'],
		'reset_refused' => [false, 'That reset was not done. You can\'t reset your own second step (use "Turn off", which asks for a code), and the person must exist. Nothing was changed.'],
	];
	if (isset($own[$code])) {
		return $own[$code];
	}
	$failed = ['empty', 'not_digits', 'wrong', 'replayed', 'locked', 'unreadable', 'not_set', 'already_on', 'no_pending', 'error'];
	if (in_array($code, $failed, true)) {
		return [false, second_step_text(second_step_result($code, ['wait' => $wait]))];
	}
	return null;
}

function second_step_render_message(): void {
	if (!isset($_GET['msg']) || !is_string($_GET['msg'])) {
		return;
	}
	$wait = isset($_GET['w']) && is_string($_GET['w']) ? absint(wp_unslash($_GET['w'])) : 0;
	$message = second_step_screen_message(sanitize_key(wp_unslash($_GET['msg'])), $wait);
	if ($message === null) {
		return;
	}
	echo '<div class="notice ' . ($message[0] ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($message[1]) . '</p></div>';
}

// ---------------------------------------------------------------------------
// Buttons (handlers)
// ---------------------------------------------------------------------------

// The first lines of every handler: signed in, and the form really came from
// this site. Returns the person's number.
function second_step_guard(string $action): int {
	if (!is_user_logged_in()) {
		wp_die('You need to sign in first.', 403);
	}
	check_admin_referer($action);
	return get_current_user_id();
}

// The code the person typed, limited to 40 characters.
function second_step_posted_code(): string {
	return substr(posted('dojo_code'), 0, 40);
}

// Back to the screen with a message. A failed result also passes the pause length.
function second_step_back(string $msg, int $wait = 0): never {
	$args = ['msg' => $msg];
	if ($wait > 0) {
		$args['w'] = $wait;
	}
	wp_safe_redirect(second_step_url($args));
	exit;
}

// "Start again": throws the waiting secret away and makes a new one.
function handle_second_step_restart(): void {
	$user_id = second_step_guard('dojo_club_second_step_restart');
	if (second_step_is_on($user_id)) {
		second_step_back('already_on');
	}
	second_step_restart($user_id);
	second_step_back('restarted');
}
add_action('admin_post_dojo_club_second_step_restart', __NAMESPACE__ . '\\handle_second_step_restart');

// First code entered: turns the second step on and shows the recovery codes once.
function handle_second_step_confirm(): void {
	$user_id = second_step_guard('dojo_club_second_step_confirm');
	$result = second_step_attempt(fn(): array => second_step_confirm($user_id, second_step_posted_code()));
	if (!$result['ok']) {
		second_step_back($result['code'], $result['wait']);
	}
	render_recovery_sheet($result['recovery'], 'Your second step is now on.');
}
add_action('admin_post_dojo_club_second_step_confirm', __NAMESPACE__ . '\\handle_second_step_confirm');

// "Check a code": is the app working? Changes nothing.
function handle_second_step_check(): void {
	$user_id = second_step_guard('dojo_club_second_step_check');
	$result = second_step_attempt(fn(): array => second_step_check($user_id, second_step_posted_code()));
	if (!$result['ok']) {
		second_step_back($result['code'], $result['wait']);
	}
	second_step_back($result['drift'] === 0 ? 'check_ok' : ($result['drift'] > 0 ? 'check_fast' : 'check_slow'));
}
add_action('admin_post_dojo_club_second_step_check', __NAMESPACE__ . '\\handle_second_step_check');

// "New recovery codes": needs a current code, replaces the old set.
function handle_second_step_recovery(): void {
	$user_id = second_step_guard('dojo_club_second_step_recovery');
	$result = second_step_attempt(fn(): array => second_step_new_recovery($user_id, second_step_posted_code()));
	if (!$result['ok']) {
		second_step_back($result['code'], $result['wait']);
	}
	render_recovery_sheet($result['recovery'], 'Here are your new recovery codes. The old ones no longer work.');
}
add_action('admin_post_dojo_club_second_step_recovery', __NAMESPACE__ . '\\handle_second_step_recovery');

// "Turn off": needs a current code.
function handle_second_step_disable(): void {
	$user_id = second_step_guard('dojo_club_second_step_disable');
	$result = second_step_attempt(fn(): array => second_step_disable($user_id, second_step_posted_code()));
	if (!$result['ok']) {
		second_step_back($result['code'], $result['wait']);
	}
	second_step_back('disabled');
}
add_action('admin_post_dojo_club_second_step_disable', __NAMESPACE__ . '\\handle_second_step_disable');

// "Reset" in the list: only for people holding the reset permission, and never for yourself.
function handle_second_step_reset(): void {
	$user_id = second_step_guard('dojo_club_second_step_reset');
	if (!current_user_can(CAP_SECOND_STEP_RESET)) {
		wp_die('You are not allowed to do this.', 403);
	}
	second_step_back(second_step_reset((int) posted('user_id'), $user_id) ? 'reset_done' : 'reset_refused');
}
add_action('admin_post_dojo_club_second_step_reset', __NAMESPACE__ . '\\handle_second_step_reset');

// ---------------------------------------------------------------------------
// The recovery codes page (shown once)
// ---------------------------------------------------------------------------

// A whole page of its own, sent straight back (no redirect, nothing saved),
// and then the request ends. The codes exist readably only here.
function render_recovery_sheet(array $codes, string $heading): never {
	nocache_headers();
	header('Content-Type: text/html; charset=utf-8');
	header('X-Robots-Tag: noindex, nofollow');
	$club = (string) settings_value('club_name');
	?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="robots" content="noindex, nofollow">
	<title>Recovery codes</title>
	<style>
		body { font-family: system-ui, sans-serif; margin: 24px; color: #111; max-width: 640px; }
		.warn { background: #fff4d6; border: 1px solid #e0b400; padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; }
		ol { padding-left: 24px; }
		li { font-family: ui-monospace, monospace; font-size: 20px; margin: 8px 0; }
		@media print { .noprint { display: none; } }
	</style>
</head>
<body>
	<h1><?php echo esc_html($club); ?>: second-step recovery codes</h1>
	<p><strong><?php echo esc_html($heading); ?></strong></p>
	<div class="warn"><strong>Keep this page private.</strong> The codes are not saved anywhere readable, so this page cannot be shown again. Print it or write them down now, then close the page. Each code works <strong>once</strong>, in place of an app code, if you lose your phone. Keep them somewhere other than the phone.</div>
	<ol>
		<?php foreach ($codes as $code) : ?>
			<li><?php echo esc_html($code); ?></li>
		<?php endforeach; ?>
	</ol>
	<p class="noprint"><button type="button" onclick="window.print()">Print</button> &nbsp; <a href="<?php echo esc_url(second_step_url()); ?>">Back to Second step</a></p>
</body>
</html>
	<?php
	exit;
}

// ---------------------------------------------------------------------------
// The screen
// ---------------------------------------------------------------------------

// One small form: a heading line, a code box and a button.
function second_step_render_code_form(string $action, string $label, string $button, string $confirm = ''): void {
	?>
	<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"<?php echo $confirm === '' ? '' : ' onsubmit="return confirm(\'' . esc_js($confirm) . '\');"'; ?> style="margin: 8px 0 16px;">
		<input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
		<?php wp_nonce_field($action); ?>
		<label><?php echo esc_html($label); ?> <input type="text" name="dojo_code" value="" maxlength="40" class="regular-text" autocomplete="one-time-code" spellcheck="false" style="max-width: 16em;"></label>
		<button type="submit" class="button"><?php echo esc_html($button); ?></button>
	</form>
	<?php
}

function page_second_step(): void {
	if (!is_user_logged_in()) {
		wp_die('You need to sign in first.', 403);
	}
	$user = wp_get_current_user();
	$on = second_step_is_on($user->ID);
	?>
	<div class="wrap">
		<h1>Second step</h1>
		<?php second_step_render_message(); ?>

		<p>A second step means that signing in needs your password <strong>and</strong> a 6-digit code from an authenticator app on your phone or computer. A stranger who learns your password still can't get in. Open-source apps that work include Aegis (Android), Ente Auth and KeePassXC.</p>

		<?php if ($on) : ?>
			<?php $left = recovery_left($user->ID); ?>
			<h2>Your second step is on</h2>
			<p>Recovery codes left: <strong><?php echo esc_html((string) $left); ?></strong> of <?php echo esc_html((string) RECOVERY_COUNT); ?>. <?php echo $left <= 2 ? 'Make a new set soon.' : ''; ?></p>

			<h3>Check a code</h3>
			<p>Is your app working? Type the code it shows now. This signs nothing in and does not use the code up. Wrong codes count towards the pause (<?php echo esc_html((string) SECOND_STEP_FAILS); ?> in a row pause app codes for 15 minutes).</p>
			<?php second_step_render_code_form('dojo_club_second_step_check', 'Code from your app:', 'Check'); ?>

			<h3>New recovery codes</h3>
			<p>Makes a fresh set of <?php echo esc_html((string) RECOVERY_COUNT); ?> and cancels the old ones. Needs a current app code or a recovery code.</p>
			<?php second_step_render_code_form('dojo_club_second_step_recovery', 'App code or recovery code:', 'Make new recovery codes', 'Make new recovery codes? The old ones stop working.'); ?>

			<h3>Turn off</h3>
			<p>Signing in needs only your password again. Needs a current app code or a recovery code.</p>
			<?php second_step_render_code_form('dojo_club_second_step_disable', 'App code or recovery code:', 'Turn off the second step', 'Turn off your second step?'); ?>
		<?php else : ?>
			<?php
			if (second_step_expected_for($user)) {
				echo '<div class="notice notice-warning inline"><p>Your role is asked to use a second step. It is not forced yet, but please set it up now.</p></div>';
			}
			$raw = second_step_begin($user->ID);
			$uri = totp_uri($raw, $user->user_login, (string) settings_value('club_name'));
			?>
			<h2>Set it up</h2>
			<p><strong>1. Add this account to your authenticator app</strong>, in either way:</p>
			<ul style="list-style: disc; margin-left: 24px;">
				<li>Choose "enter a key" or "setup key" in the app and type this secret (time based, 6 digits): <code style="user-select: all; font-size: 15px;"><?php echo esc_html(base32_encode($raw)); ?></code></li>
				<li>Or open this link, or paste it into an app that accepts links: <a href="<?php echo esc_url($uri, ['otpauth']); ?>">add to my app</a><br><input type="text" readonly value="<?php echo esc_attr($uri); ?>" class="large-text" onfocus="this.select();" style="margin-top: 4px;"></li>
			</ul>
			<p class="description">This secret is shown only to you, on this screen. Don't send it to anyone. There is no QR code on purpose.</p>
			<p><strong>2. Enter the first code your app shows</strong> to turn the second step on. You will then get <?php echo esc_html((string) RECOVERY_COUNT); ?> recovery codes, once.</p>
			<?php second_step_render_code_form('dojo_club_second_step_confirm', '6-digit code:', 'Turn on the second step'); ?>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Make a new secret? Anything you added to an app from this screen stops matching.');">
				<input type="hidden" name="action" value="dojo_club_second_step_restart">
				<?php wp_nonce_field('dojo_club_second_step_restart'); ?>
				<button type="submit" class="button-link">Start again with a new secret</button>
			</form>
		<?php endif; ?>

		<?php if (current_user_can(CAP_SECOND_STEP_RESET)) : ?>
			<hr>
			<h2>Reset someone else's second step</h2>
			<p>For a lost phone with no recovery codes. They set it up again the next time they visit this screen. You can't reset your own (use "Turn off", which asks for a code). Every reset is written to the audit log.</p>
			<table class="widefat striped" style="max-width: 760px;">
				<thead><tr><th>Account</th><th>Roles</th><th>Second step</th><th></th></tr></thead>
				<tbody>
				<?php foreach (second_step_people() as $person) : ?>
					<?php
					$roles = [];
					foreach ($person->roles as $slug) {
						$roles[] = DOJO_ROLES[$slug]['label'] ?? ucfirst($slug);
					}
					$person_on = second_step_is_on($person->ID);
					if (!$person_on) {
						$state = 'Off';
					} elseif (second_step_secret($person->ID) === null) {
						$state = 'On, but can\'t be read (use reset)';
					} else {
						$state = 'On';
					}
					?>
					<tr>
						<td><?php echo esc_html($person->user_login); ?></td>
						<td><?php echo esc_html(implode(', ', $roles)); ?></td>
						<td><?php echo esc_html($state); ?></td>
						<td>
							<?php if ($person_on && $person->ID !== $user->ID) : ?>
								<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Reset this second step? They will have to set it up again.');">
									<input type="hidden" name="action" value="dojo_club_second_step_reset">
									<input type="hidden" name="user_id" value="<?php echo esc_attr((string) $person->ID); ?>">
									<?php wp_nonce_field('dojo_club_second_step_reset'); ?>
									<button type="submit" class="button">Reset</button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

// ---------------------------------------------------------------------------
// Warnings and the profile link
// ---------------------------------------------------------------------------

// Notices at the top of wp-admin pages, for the signed-in person only:
//   - a recovery code was used to sign in (shown once, then forgotten)
//   - a role asked to have a second step has none (warning only, nothing is blocked)
//   - few recovery codes left
function second_step_notices(): void {
	$user = wp_get_current_user();
	if (!$user->exists()) {
		return;
	}

	$left_after_use = get_user_meta($user->ID, META_NOTICE, true);
	if ($left_after_use !== '' && $left_after_use !== false) {
		delete_user_meta($user->ID, META_NOTICE);
		echo '<div class="notice notice-warning"><p>You signed in with a recovery code, so it is used up. <strong>' . esc_html((string) absint($left_after_use)) . '</strong> left. If your phone is lost or replaced, set up the second step again. <a href="' . esc_url(second_step_url()) . '">Open Second step</a>.</p></div>';
	}

	// The Second step screen already says all this, so don't repeat it there.
	$here = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
	if ($here === SECOND_STEP_PAGE) {
		return;
	}
	if (!second_step_is_on($user->ID)) {
		if (second_step_expected_for($user)) {
			echo '<div class="notice notice-warning"><p>Dojo Club: your role is asked to use a second step when signing in, and you have not set one up. It is not forced yet, but please do it now. <a href="' . esc_url(second_step_url()) . '">Set up the second step</a>.</p></div>';
		}
		return;
	}
	if (recovery_left($user->ID) <= 2) {
		echo '<div class="notice notice-warning"><p>Dojo Club: you have ' . esc_html((string) recovery_left($user->ID)) . ' second-step recovery code(s) left. <a href="' . esc_url(second_step_url()) . '">Make a new set</a>.</p></div>';
	}
}
add_action('admin_notices', __NAMESPACE__ . '\\second_step_notices');

// A short block on a person's own profile page, pointing to the screen. It is
// a link and not a form, because the profile page is already one big form.
function second_step_profile_block(\WP_User $user): void {
	echo '<h2>Dojo Club second step</h2><p>Second step: <strong>' . (second_step_is_on($user->ID) ? 'on' : 'off') . '</strong>. <a href="' . esc_url(second_step_url()) . '">Open Second step</a> to set it up, check it or turn it off.</p>';
}
add_action('show_user_profile', __NAMESPACE__ . '\\second_step_profile_block');
