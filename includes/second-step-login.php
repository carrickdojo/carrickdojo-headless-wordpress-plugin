<?php
// The second step on the WordPress login page (wp-login.php), and the doors
// that would let someone skip it.
//
// How it works: the login form gets one extra box, "Second step code".
// People without a second step leave it empty. When someone signs in with a
// RIGHT password and has a second step on, the box must hold a right app code
// or one recovery code, or the sign-in is refused. Because the code is only
// checked after the password is right, a stranger who does not know the
// password can't use this to lock anyone out.
//
// What this does NOT do: it does not stop a person who is already signed in.
// A second step is asked for at the next sign-in. Rules and storage are in
// second-step.php.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// Holds the sentence to show on the login page for this request (or null).
// hardening.php replaces every login error with one generic sentence, so that
// the login page never says which account names exist. Our second-step
// sentences are different: they are only ever made after the password was
// right, so they reveal nothing to a stranger, and they must be clear.
function second_step_login_message(?string $set = null): ?string {
	static $message = null;
	if ($set !== null) {
		$message = $set;
	}
	return $message;
}

// Adds the extra box to the login form. autocomplete="one-time-code" lets a
// password manager offer the code. The box is never pre-filled.
function second_step_login_field(): void {
	?>
	<p>
		<label for="dojo_second_step">Second step code</label>
		<input type="text" name="dojo_second_step" id="dojo_second_step" class="input" value="" size="20" maxlength="40" autocomplete="one-time-code" spellcheck="false">
	</p>
	<p class="description">Only if you have set up a second step: the 6-digit code from your authenticator app, or one recovery code. Otherwise leave this empty.</p>
	<?php
}
add_action('login_form', __NAMESPACE__ . '\\second_step_login_field');

// Runs after WordPress has checked the password. $user is a user if the
// password was right, or an error if it was not (then we do nothing).
function second_step_login_check(mixed $user, string $username, string $password): mixed {
	if (!($user instanceof \WP_User)) {
		return $user;
	}
	// No password given means WordPress is only re-reading an existing sign-in
	// cookie, not signing in. Leave that alone.
	if ($password === '') {
		return $user;
	}
	if (!second_step_is_on($user->ID)) {
		return $user;
	}

	$posted = $_POST['dojo_second_step'] ?? '';
	$typed = is_string($posted) ? substr(trim(wp_unslash($posted)), 0, 40) : '';
	$result = second_step_attempt(fn(): array => second_step_verify($user->ID, $typed));

	if ($result['ok']) {
		if ($result['method'] === 'recovery') {
			// Tell the person on their next screen, once, that a code was used up.
			update_user_meta($user->ID, META_NOTICE, $result['left']);
			audit_log('second_step_recovery_used', 'A recovery code was used to sign in.', 'user #' . $user->ID);
		}
		return $user;
	}

	$text = 'Second step: ' . second_step_text($result, true);
	second_step_login_message($text);
	return new \WP_Error('dojo_second_step', $text);
}
// Priority 100: after WordPress's own password checks (which run at 20 and 30).
add_filter('authenticate', __NAMESPACE__ . '\\second_step_login_check', 100, 3);

// Application passwords (a way to sign in to the REST API with a long password
// and no second step) are off for anyone in the four roles and anyone who has
// a second step on. XML-RPC, the other side door, is already closed in
// hardening.php. Our own routes use the X-Dojo-Secret header, not these.
function second_step_app_passwords(bool $available, \WP_User $user): bool {
	if (second_step_expected_for($user) || second_step_is_on($user->ID)) {
		return false;
	}
	return $available;
}
add_filter('wp_is_application_passwords_available_for_user', __NAMESPACE__ . '\\second_step_app_passwords', 10, 2);
