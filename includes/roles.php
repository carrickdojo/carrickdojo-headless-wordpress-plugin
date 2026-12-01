<?php
// The dojo's roles, and the few permissions ("capabilities") they hold.
//
// A WordPress role is a named job. A capability is one permission, such as
// "can change the club settings". Code never checks "is this person a
// Champion?". It checks "does this person have the permission?", so a
// permission can move between roles without changing any other code.
//
// For now only six permissions exist. More are added with the features
// that need them. One person can hold several roles.
//
// Not done yet (planned): the guard rails (nobody changes their own roles;
// only the Champion or Safeguarding Officer grants registry access).

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// The permissions.
const CAP_SETTINGS = 'dojo_manage_settings'; // Change the club settings.
const CAP_SECRETS = 'dojo_manage_secrets'; // Regenerate the live and test secrets.
const CAP_AUDIT = 'dojo_view_audit'; // Read the audit log.
const CAP_YEARS = 'dojo_manage_years'; // Create (New Year), edit, end and delete dojo years.
const CAP_SESSIONS = 'dojo_manage_sessions'; // Cancel, move and edit sessions.
const CAP_SECOND_STEP_RESET = 'dojo_reset_second_step'; // Reset another person's second step (lost phone).

const ALL_CAPS = [CAP_SETTINGS, CAP_SECRETS, CAP_AUDIT, CAP_YEARS, CAP_SESSIONS, CAP_SECOND_STEP_RESET];

// The roles: name shown to people, and the permissions each one holds.
// Every role also gets WordPress's basic "read" permission, so the person can sign in.
const DOJO_ROLES = [
	'dojo_champion' => ['label' => 'Champion', 'caps' => [CAP_SETTINGS, CAP_AUDIT, CAP_YEARS, CAP_SESSIONS, CAP_SECOND_STEP_RESET]],
	'dojo_safeguarding_officer' => ['label' => 'Safeguarding Officer', 'caps' => [CAP_AUDIT, CAP_SECOND_STEP_RESET]],
	'dojo_technical_mentor' => ['label' => 'Technical Mentor', 'caps' => [CAP_SESSIONS, CAP_SECOND_STEP_RESET]],
	'dojo_mentor' => ['label' => 'Mentor', 'caps' => [CAP_SESSIONS]],
	'dojo_volunteer' => ['label' => 'Volunteer', 'caps' => []],
	'dojo_committee' => ['label' => 'Committee', 'caps' => []],
	// The Webmaster holds the keys (settings and secrets). The audit log is
	// what keeps this role accountable, so it can't read the log's private detail.
	'dojo_webmaster' => ['label' => 'Webmaster', 'caps' => [CAP_SETTINGS, CAP_SECRETS, CAP_YEARS, CAP_SESSIONS, CAP_SECOND_STEP_RESET]],
];

// Creates the roles if missing, and makes each role's permissions match the
// list above. Safe to run many times. The built-in Administrator role gets
// every permission, because WordPress can't stop an administrator giving
// themselves anything anyway.
function roles_sync(): void {
	foreach (DOJO_ROLES as $slug => $role_info) {
		$role = get_role($slug);
		if ($role === null) {
			add_role($slug, $role_info['label'], ['read' => true]);
			$role = get_role($slug);
		}
		if ($role === null) {
			continue;
		}
		foreach (ALL_CAPS as $cap) {
			if (in_array($cap, $role_info['caps'], true)) {
				$role->add_cap($cap);
			} else {
				$role->remove_cap($cap);
			}
		}
	}

	$administrator = get_role('administrator');
	if ($administrator !== null) {
		foreach (ALL_CAPS as $cap) {
			$administrator->add_cap($cap);
		}
	}
}
