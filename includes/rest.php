<?php
// The plugin's REST API: the address the club site's server calls.
//
// Addresses look like:  https://cms.example.org/json/dojo/v1/stadas
//   json       the prefix we set (WordPress's default is "wp-json")
//   dojo/v1    this plugin, version 1 of its API
//   stadas     the route (Irish for "status"; route names are Irish, ASCII, no fadas)
//
// EVERY route here needs the secret in the "X-Dojo-Secret" header. There are
// no public routes. Which secret matched (live or test) decides whether the
// request is for live or test data.
//
// Note: the /json prefix needs "pretty permalinks" in WordPress (Settings >
// Permalinks: anything but "Plain"). Without them, use
// ?rest_route=/dojo/v1/stadas instead.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The part every one of our routes starts with.
const REST_NAMESPACE = 'dojo/v1';

// Use "json" instead of WordPress's default "wp-json".
add_filter('rest_url_prefix', static fn(): string => 'json');

// Registers our routes. Runs when WordPress sets up its REST API.
function register_routes(): void {
	register_rest_route(
		REST_NAMESPACE,
		'/stadas',
		[
			'methods' => 'GET',
			'callback' => __NAMESPACE__ . '\\route_status',
			'permission_callback' => __NAMESPACE__ . '\\rest_permission',
		]
	);
}
add_action('rest_api_init', __NAMESPACE__ . '\\register_routes');

// The gatekeeper for every route: allowed only with a correct secret.
// A wrong or missing secret gets the same plain answer, giving nothing away.
function rest_permission(\WP_REST_Request $request): true|\WP_Error {
	$scope = secrets_scope_for_request($request);
	if ($scope !== null) {
		// From here on, every query in this request is limited to this scope.
		scope_set($scope);
		return true;
	}
	return new \WP_Error('dojo_unauthorised', 'Not allowed.', ['status' => 401]);
}

// GET /dojo/v1/stadas: "is the plugin there, and which scope is this secret?"
// Used to test the connection. Returns no personal data.
function route_status(\WP_REST_Request $request): \WP_REST_Response {
	$settings = settings_get();
	return rest_ensure_response(
		[
			'plugin' => 'dojo-club',
			'version' => VERSION,
			'scope' => secrets_scope_for_request($request),
			'club' => $settings['club_name'],
			'time' => gmdate('c'),
		]
	);
}

// Adds safe headers to every response from our routes:
//   no-store   no browser or middleman may keep a copy of the answer
//   nosniff    the browser must trust the file type we say it is
// (WordPress's usual page headers aren't sent for REST answers, so we add them here.)
function rest_response_headers(\WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request): \WP_REST_Response {
	if (str_starts_with($request->get_route(), '/' . REST_NAMESPACE . '/')) {
		$response->header('Cache-Control', 'private, no-store');
		$response->header('X-Content-Type-Options', 'nosniff');
		$response->header('Referrer-Policy', 'no-referrer');
	}
	return $response;
}
add_filter('rest_post_dispatch', __NAMESPACE__ . '\\rest_response_headers', 10, 3);
