<?php
// The REST routes for sessions, which the club site reads.
//
// Route names are in Irish (see "API route names" in docs/design.md):
//   seisean   a session (the plural is "seisiuin": routes are written without fadas)
//   anocht    tonight
//
//   GET /dojo/v1/seisiuin               the sessions, optionally ?from=YYYY-MM-DD&to=YYYY-MM-DD
//   GET /dojo/v1/seisiuin/anocht        tonight's session (club timezone), or none
//   GET /dojo/v1/seisiuin/YYYY-MM-DD    one session by its date
//
// Like every route, these need the X-Dojo-Secret header, and they only see
// sessions of the secret's scope (live or test). Cancelled sessions are
// returned too (status "cancelled"), so a calendar can show them struck out.
// Each session says whether it is a one-off ("oneoff": true).
// Nothing here returns personal data.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The most sessions one list request returns. More than a dojo year has.
const MAX_SESSIONS_PER_REQUEST = 400;

function register_session_routes(): void {
	$gate = __NAMESPACE__ . '\\rest_permission';

	// A list. The "args" check the optional from and to dates: a date must look
	// like 2026-12-08 (four digits, two digits, two digits).
	register_rest_route(
		REST_NAMESPACE,
		'/seisiuin',
		[
			'methods' => 'GET',
			'callback' => __NAMESPACE__ . '\\route_sessions',
			'permission_callback' => $gate,
			'args' => [
				'from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
				'to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
			],
		]
	);

	// Tonight. This is registered before the date route, and can't be mistaken
	// for a date because it has no digits.
	register_rest_route(
		REST_NAMESPACE,
		'/seisiuin/anocht',
		[
			'methods' => 'GET',
			'callback' => __NAMESPACE__ . '\\route_session_tonight',
			'permission_callback' => $gate,
		]
	);

	// One session by date. (?P<date>...) names the part of the address that
	// matches, so the callback can read it as "date".
	register_rest_route(
		REST_NAMESPACE,
		'/seisiuin/(?P<date>\d{4}-\d{2}-\d{2})',
		[
			'methods' => 'GET',
			'callback' => __NAMESPACE__ . '\\route_session_one',
			'permission_callback' => $gate,
		]
	);
}
add_action('rest_api_init', __NAMESPACE__ . '\\register_session_routes');

// The list of sessions, oldest first.
function route_sessions(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
	global $wpdb;
	$table = sessions_table();

	// The status condition is built from our own fixed list, so it is safe to place in the query.
	$statuses = "'" . implode("','", PUBLIC_SESSION_STATUSES) . "'";
	$where = scope_where() . " AND status IN ({$statuses})";

	foreach (['from' => '>=', 'to' => '<='] as $param => $operator) {
		$value = $request->get_param($param);
		if ($value === null || $value === '') {
			continue;
		}
		if (!is_string($value) || !date_valid($value)) {
			return new \WP_Error('dojo_bad_date', 'Not a valid date.', ['status' => 400]);
		}
		$where .= $wpdb->prepare(" AND session_on {$operator} %s", $value);
	}

	$rows = $wpdb->get_results(
		"SELECT * FROM {$table} WHERE {$where} ORDER BY session_on ASC LIMIT " . MAX_SESSIONS_PER_REQUEST,
		ARRAY_A
	);
	$rows = is_array($rows) ? $rows : [];

	return rest_ensure_response(['sessions' => array_map(__NAMESPACE__ . '\\session_public', $rows)]);
}

// Tonight's session: the session whose date is today in the club's timezone.
// Returns {"date": "...", "session": {...} or null}.
function route_session_tonight(\WP_REST_Request $request): \WP_REST_Response {
	$today = club_today();
	$row = session_get_by_date($today);
	$visible = $row !== null && in_array($row['status'], PUBLIC_SESSION_STATUSES, true);

	return rest_ensure_response(
		[
			'date' => $today,
			'session' => $visible ? session_public($row) : null,
		]
	);
}

// One session by date.
function route_session_one(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
	$date = (string) $request->get_param('date');
	$row = date_valid($date) ? session_get_by_date($date) : null;

	if ($row === null || !in_array($row['status'], PUBLIC_SESSION_STATUSES, true)) {
		return new \WP_Error('dojo_not_found', 'Not found.', ['status' => 404]);
	}
	return rest_ensure_response(['session' => session_public($row)]);
}
