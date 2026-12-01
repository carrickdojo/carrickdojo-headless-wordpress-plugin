<?php
// The "scope" of a request: LIVE or TEST.
//
// Every row of club data is stamped live or test, and a request may only touch
// rows of its own scope. The scope comes from which secret the club site sent
// (rest.php sets it), or, in wp-admin, from the screen the person chose.
// This is what keeps test data from ever touching live data.
//
// To make it hard to get wrong, every query on a scoped table must add
// scope_where() to its WHERE part. It is built to FAIL CLOSED: if no scope has
// been set, it produces a condition that matches nothing, so a forgotten
// scope returns no rows instead of the wrong ones.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// Holds the scope for the current request, and nothing else.
// Call with $write = true to set it. Call without to read it.
// (A "static" variable keeps its value between calls within one request.)
function scope_store(?string $new = null, bool $write = false): ?string {
	static $current = null;
	if ($write) {
		$current = $new;
	}
	return $current;
}

// The scope of this request, or null if none has been set yet.
function scope_current(): ?string {
	return scope_store();
}

// Sets the scope for this request. Only "live" and "test" are allowed (or null to clear it).
function scope_set(?string $scope): void {
	if ($scope !== null && !in_array($scope, SECRET_SCOPES, true)) {
		throw new \InvalidArgumentException('Unknown scope.');
	}
	scope_store($scope, true);
}

// The scope to use when SAVING a row. Stops with an error if none is set,
// so a row can never be saved without a scope.
function scope_require(): string {
	$scope = scope_current();
	if ($scope === null) {
		throw new \LogicException('No scope set for this request.');
	}
	return $scope;
}

// A piece of a SQL WHERE clause that limits a query to one scope, for example:
//     scope = 'live'
// Use it like:  "SELECT ... FROM {$table} WHERE " . scope_where() . " AND ..."
//   $scope  which scope to use. Leave out to use the request's scope.
//   $alias  the table's short name in the query, if it has one ("s" gives s.scope).
// With no scope set, it returns "1 = 0", which is never true, so the query
// finds nothing.
function scope_where(?string $scope = null, string $alias = ''): string {
	global $wpdb;

	$scope ??= scope_current();
	if ($scope === null || !in_array($scope, SECRET_SCOPES, true)) {
		return '1 = 0';
	}

	// The alias goes straight into the query text, so only plain letters and
	// underscores are allowed (for example "s" or "dojo_sessions").
	if ($alias !== '' && preg_match('/^[a-z_]+$/', $alias) !== 1) {
		return '1 = 0';
	}
	$column = $alias === '' ? 'scope' : $alias . '.scope';

	return $wpdb->prepare("{$column} = %s", $scope);
}
