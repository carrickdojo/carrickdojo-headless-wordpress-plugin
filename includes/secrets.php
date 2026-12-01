<?php
// The two secrets that let the club site talk to this plugin: a LIVE secret
// and a TEST secret.
//
// How it works: the club site's server sends one of them in the
// "X-Dojo-Secret" header with every request. The plugin checks it. Which
// secret matched also tells the plugin whether the request is for live or
// test data, so test data can never touch live data.
//
// We never store a secret itself. We store only its SHA-256 "hash": a fixed
// scrambled fingerprint that can't be turned back into the secret. To check a
// secret, we scramble what we were sent and compare the two fingerprints. So
// even someone who reads the database can't learn the secrets.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

const SECRETS_OPTION = 'dojo_club_secrets';

// The only two scopes there are.
const SECRET_SCOPES = ['live', 'test'];

// The name of the header the secret travels in.
const SECRET_HEADER = 'X-Dojo-Secret';

// Makes a new random secret for a scope, saves its hash (replacing the old
// one, which stops working at once), and returns the secret itself.
// The secret is shown to the person ONCE and is never stored in readable form.
function secrets_generate(string $scope): string {
	if (!in_array($scope, SECRET_SCOPES, true)) {
		throw new \InvalidArgumentException('Unknown secret scope.');
	}

	// 32 random bytes written as 64 letters and digits (hex). random_bytes
	// is PHP's secure random generator, safe for secrets.
	$plain = bin2hex(random_bytes(32));

	$all = get_option(SECRETS_OPTION, []);
	if (!is_array($all)) {
		$all = [];
	}
	$all[$scope] = [
		'hash' => hash('sha256', $plain),
		'set_on' => gmdate('Y-m-d'),
	];
	// The last "false" keeps this option out of the list WordPress loads on
	// every page, so the hashes aren't held in memory when not needed.
	update_option(SECRETS_OPTION, $all, false);

	return $plain;
}

// Works out which scope a secret belongs to.
// Returns "live", "test", or null if it matches neither.
function secrets_scope_for(string $plain): ?string {
	if ($plain === '') {
		return null;
	}

	$all = get_option(SECRETS_OPTION, []);
	if (!is_array($all)) {
		return null;
	}

	$given = hash('sha256', $plain);
	$found = null;
	foreach (SECRET_SCOPES as $scope) {
		$stored = $all[$scope]['hash'] ?? null;
		// hash_equals compares in constant time: it takes the same time
		// whether the first letter or the last differs, so timing can't be
		// used to guess a hash. We check both scopes without stopping early.
		if (is_string($stored) && hash_equals($stored, $given)) {
			$found = $scope;
		}
	}
	return $found;
}

// Works out the scope for a REST request, from its X-Dojo-Secret header.
// Returns "live", "test", or null (no header, or a wrong secret).
function secrets_scope_for_request(\WP_REST_Request $request): ?string {
	$header = $request->get_header(SECRET_HEADER);
	if (!is_string($header)) {
		return null;
	}
	return secrets_scope_for(trim($header));
}

// For the admin screen: the date each secret was set, or null if never set.
// Never returns a hash.
function secrets_status(): array {
	$all = get_option(SECRETS_OPTION, []);
	if (!is_array($all)) {
		$all = [];
	}
	$status = [];
	foreach (SECRET_SCOPES as $scope) {
		$set_on = $all[$scope]['set_on'] ?? null;
		$status[$scope] = is_string($set_on) ? $set_on : null;
	}
	return $status;
}
