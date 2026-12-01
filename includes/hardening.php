<?php
// Closing the doors WordPress leaves open by default.
//
// The club's WordPress is "headless": nobody browses it directly. People use
// wp-admin to manage the club, and the club site's server talks to it through
// the REST API (with a secret). So everything else is shut:
//
//   - the public website (front page, posts, search, sitemaps),
//   - WordPress's own REST routes for anyone not signed in (including the
//     list of users, which would give away mentors' account names),
//   - XML-RPC (an old remote-control door that attackers love),
//   - the helpful error messages on the login page that confirm which
//     account names exist.
//
// Our own routes (/dojo/v1/...) are NOT closed here. They have their own
// secret check in rest.php.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// REST: anyone not signed in may use only our own routes.
// (wp-admin pages that use REST are signed in, so they keep working.)
// A route is the path part of a REST address, for example "/wp/v2/users".
function rest_close_core_routes(mixed $result, \WP_REST_Server $server, \WP_REST_Request $request): mixed {
	// If something else already decided the answer, leave it alone.
	if ($result !== null) {
		return $result;
	}
	if (is_user_logged_in()) {
		return $result;
	}
	if (str_starts_with($request->get_route(), '/dojo/v1/')) {
		return $result;
	}
	return new \WP_Error('dojo_rest_closed', 'Not available.', ['status' => 401]);
}
add_filter('rest_pre_dispatch', __NAMESPACE__ . '\\rest_close_core_routes', 10, 3);

// Stop WordPress advertising its REST address in every page's head and headers.
remove_action('wp_head', 'rest_output_link_wp_head');
remove_action('template_redirect', 'rest_output_link_header', 11);

// XML-RPC off, and no "X-Pingback" header pointing to it.
add_filter('xmlrpc_enabled', '__return_false');
add_filter('xmlrpc_methods', '__return_empty_array');
function remove_pingback_header(array $headers): array {
	unset($headers['X-Pingback']);
	return $headers;
}
add_filter('wp_headers', __NAMESPACE__ . '\\remove_pingback_header');

// No public sitemaps (they list posts and authors).
add_filter('wp_sitemaps_enabled', '__return_false');

// The login page says only "wrong username or password", never which one.
// One exception: the second-step sentence (second-step-login.php). It is made
// only after the password was right, so it tells a stranger nothing, and it
// has to say clearly what to do next.
function generic_login_error(): string {
	$second_step = second_step_login_message();
	if ($second_step !== null) {
		return esc_html($second_step);
	}
	return 'Sign-in failed. Check your details and try again.';
}
add_filter('login_errors', __NAMESPACE__ . '\\generic_login_error');

// The public website is closed: anyone not signed in gets a plain "not found".
// Signed-in people may still see it (for example to preview something).
// This runs before WordPress picks a page. It does not affect wp-admin, the
// login page or the REST API, which don't go through this step.
function close_public_site(): void {
	if (is_user_logged_in()) {
		return;
	}
	status_header(404);
	nocache_headers();
	header('Content-Type: text/plain; charset=utf-8');
	echo 'Not found.';
	exit;
}
add_action('template_redirect', __NAMESPACE__ . '\\close_public_site', -100);

// Safe-by-default browser instructions, added to every page WordPress sends.
//   nosniff    the browser must trust the file type we say it is
//   Referrer   don't tell other sites which page the visitor came from
//   Permissions   switch off camera, microphone and location
function security_headers(): void {
	header('X-Content-Type-Options: nosniff');
	header('Referrer-Policy: same-origin');
	header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}
add_action('send_headers', __NAMESPACE__ . '\\security_headers');
