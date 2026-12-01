<?php
// The REST routes for signing in. "rochtain" is Irish for "access".
//
//   POST /dojo/v1/rochtain/isteach   sign in: send {"code": "RED-FOX"}, get a token
//   POST /dojo/v1/rochtain/amach     sign out: the token stops working
//   GET  /dojo/v1/rochtain/mise      "me": who the token says you are
//
// Like every route, these need the X-Dojo-Secret header (which also decides
// live or test). After sign-in, the club site sends the token it was given in
// the X-Dojo-Token header on amach and mise (and on later routes that need a
// signed-in visitor). The logic is in access.php.
//
// A visitor is a kind (member, mentor or screen) and a session. There is no
// name or account: nothing here is personal data.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The header the sign-in token travels in.
const TOKEN_HEADER = 'X-Dojo-Token';

function register_access_routes(): void {
	$gate = __NAMESPACE__ . '\\rest_permission';

	register_rest_route(
		REST_NAMESPACE,
		'/rochtain/isteach',
		[
			'methods' => 'POST',
			'callback' => __NAMESPACE__ . '\\route_signin',
			'permission_callback' => $gate,
			'args' => ['code' => ['type' => 'string', 'required' => true]],
		]
	);
	register_rest_route(
		REST_NAMESPACE,
		'/rochtain/amach',
		[
			'methods' => 'POST',
			'callback' => __NAMESPACE__ . '\\route_signout',
			'permission_callback' => $gate,
		]
	);
	register_rest_route(
		REST_NAMESPACE,
		'/rochtain/mise',
		[
			'methods' => 'GET',
			'callback' => __NAMESPACE__ . '\\route_me',
			'permission_callback' => $gate,
		]
	);
}
add_action('rest_api_init', __NAMESPACE__ . '\\register_access_routes');

// The token sent in the header, or "" if none.
function token_from_request(\WP_REST_Request $request): string {
	return trim((string) $request->get_header(TOKEN_HEADER));
}

// POST rochtain/isteach
function route_signin(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
	$result = signin((string) $request->get_param('code'));

	if (!$result['ok']) {
		if ($result['status'] === 429) {
			$response = new \WP_REST_Response(['code' => 'dojo_locked', 'message' => 'Too many wrong codes. Please wait a few minutes, then try again.'], 429);
			$response->header('Retry-After', (string) ATTEMPT_WINDOW);
			return $response;
		}
		return new \WP_Error('dojo_bad_code', 'That code did not work. Check it, or ask a mentor for tonight\'s code.', ['status' => 401]);
	}

	return rest_ensure_response(
		[
			'token' => $result['token'],
			'kind' => $result['kind'],
			'session' => session_public($result['session']),
			'idle_seconds' => TOKEN_IDLE_SECONDS,
		]
	);
}

// POST rochtain/amach
function route_signout(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
	$token = token_from_request($request);
	if ($token === '') {
		return new \WP_Error('dojo_no_token', 'No token was sent.', ['status' => 401]);
	}
	token_revoke($token);
	return rest_ensure_response(['signed_out' => true]);
}

// GET rochtain/mise
function route_me(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
	$row = token_find(token_from_request($request), time());
	$session = $row === null ? null : session_get((int) $row['session_id']);
	// A session cancelled after sign-in ends the sign-in too.
	if ($row === null || $session === null || $session['status'] === 'cancelled') {
		return new \WP_Error('dojo_not_signed_in', 'Not signed in. Enter tonight\'s code again.', ['status' => 401]);
	}

	// Seconds left: the sooner of the idle limit and the end of the session day.
	$left = min(strtotime($row['idle_until'] . ' UTC'), strtotime($row['valid_until'] . ' UTC')) - time();
	return rest_ensure_response(
		[
			'kind' => $row['kind'],
			'scope' => scope_require(),
			'session' => session_public($session),
			'expires_in' => max(0, $left),
		]
	);
}
