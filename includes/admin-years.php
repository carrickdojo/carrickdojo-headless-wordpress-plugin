<?php
// The "New Year" and "End Year" screens in wp-admin. The logic is in years.php.
//
//   New Year   creates a dojo year AND its sessions in one go. The sessions are
//              either generated from the club weekday, or taken from an earlier
//              year's dates. The same form edits a year's name, dates, halves
//              and breaks (editing never touches the sessions).
//   End Year   archives a year once it has no future sessions left, and deletes
//              a year that was created by mistake.
//
// This file also holds a few helpers the Sessions screen shares: the live/test
// switch, the redirect after saving, the notice messages, and keeping what was
// typed when a form is refused.
//
// How a button works: each button is a small form that posts to admin-post.php
// with a hidden "action". WordPress sends it to the matching handler below,
// which checks the permission and the nonce (a one-time pass proving the form
// came from this site), does the work, then redirects back with a notice.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// ---------------------------------------------------------------------------
// Helpers shared with the Sessions screen
// ---------------------------------------------------------------------------

// Works out which scope the screen is showing (live or test) from ?scope= or
// the form's hidden scope field, sets it for this request, and returns it.
// Anything unknown means "live".
function admin_scope(): string {
	$raw = isset($_REQUEST['scope']) ? sanitize_key(wp_unslash((string) $_REQUEST['scope'])) : 'live';
	$scope = in_array($raw, SECRET_SCOPES, true) ? $raw : 'live';
	scope_set($scope);
	return $scope;
}

// The address of one of our screens, keeping the scope.
function admin_url_for(string $page, string $scope, array $args = []): string {
	return add_query_arg(array_merge(['page' => $page, 'scope' => $scope], $args), admin_url('admin.php'));
}

// Sends the browser back to a screen, with a notice code (and up to two numbers).
function admin_back(string $page, string $scope, string $notice, array $args = []): never {
	wp_safe_redirect(admin_url_for($page, $scope, array_merge(['notice' => $notice], $args)));
	exit;
}

// Draws the Live / Test switch above a screen.
function render_scope_switch(string $page, string $scope, array $args = []): void {
	echo '<p>Showing: ';
	foreach (SECRET_SCOPES as $option) {
		$label = ucfirst($option) . ' data';
		if ($option === $scope) {
			echo '<strong>' . esc_html($label) . '</strong> ';
		} else {
			echo '<a href="' . esc_url(admin_url_for($page, $option, $args)) . '">' . esc_html($label) . '</a> ';
		}
	}
	echo '<span class="description">(Test data is never seen by the live secret.)</span></p>';
}

// The sentences for the notice and error codes. Rule (see AGENTS.md): every
// message says what happened and what to do next, and names Live or Test data
// where it matters. Sentences only, no personal data.
// %1$d and %2$d are filled with the two numbers in the address (a and b).
function admin_messages(): array {
	return [
		'saved' => 'Saved.',
		'year_created' => 'Year created. %1$d session(s) were created; %2$d date(s) were left out (in a break, outside the year, or already used).',
		'ended' => 'Year ended.',
		'year_deleted' => 'Year and its sessions deleted.',
		'session_added' => 'One-off session added.',
		'cancelled' => 'Session cancelled.',
		'reinstated' => 'Session reinstated.',
		'moved' => 'Session moved.',
		'codes_deleted' => '%1$d code(s) deleted. They no longer work.',
		'bulk_cancelled' => '%1$d session(s) cancelled; %2$d skipped because they were already cancelled.',
		'bulk_reinstated' => '%1$d session(s) reinstated; %2$d skipped because they were not cancelled.',
		'bulk_none' => 'Nothing was done. Tick at least one session first.',
		'year_name' => 'The year name must be 1 to 20 letters, digits, spaces or hyphens, for example 2026-27. Nothing was saved.',
		'year_dates' => 'Give a valid start date and end date for the year. Nothing was saved.',
		'year_order' => 'The year cannot end before it starts. Check the two dates. Nothing was saved.',
		'year_long' => 'A year can be at most ' . MAX_YEAR_DAYS . ' days long. Check the dates for a typo. Nothing was saved.',
		'year_half' => 'Each half needs a name and a valid start and end date, with the end not before the start. Nothing was saved.',
		'year_break' => 'Each break needs a valid start and end date, with the end not before the start. Nothing was saved.',
		'year_exists' => 'A year with that name already exists in this data. Choose a different name. Nothing was saved.',
		'year_ended' => 'That year has already been ended.',
		'year_open' => 'That year still has future sessions that are not cancelled. Cancel them first (Sessions, tick them, Cancel ticked), then end the year.',
		'year_sessions_outside' => 'Some of this year\'s sessions would fall outside the new dates. Keep the dates wide enough to contain every session. Nothing was saved.',
		'delete_name' => 'The name you typed does not match the year, so nothing was deleted. Type the year\'s name exactly.',
		'oneoff_no_year' => 'There is no active dojo year covering that date, so the session was not added. Create the year first (New Year).',
		'oneoff_no_year_live' => 'There is no active Live dojo year covering that date, so the session was not added. Create the year first: New Year, with Live data showing.',
		'oneoff_no_year_test' => 'There is no active Test dojo year covering that date, so the session was not added. Create one first: New Year, with Test data showing. You can take its dates from a Live year.',
		'cancel_state' => 'Only a planned or changed session can be cancelled. That session is already cancelled.',
		'reinstate_state' => 'Only a cancelled session can be reinstated. That session is not cancelled.',
		'move_state' => 'A cancelled session cannot be moved. Reinstate it first, then move it.',
		'session_date' => 'Give a valid date.',
		'session_outside' => 'The new date must be inside the dojo year. Pick a date between its start and end.',
		'session_same' => 'That is already the session\'s date. Pick a different date.',
		'session_taken' => 'Another session already uses that date in this data. Pick a different date.',
		'session_time' => 'Times must look like 18:30, or be left empty. Nothing was saved.',
		'codes_session' => 'Codes can only be made for a session that is still on (planned or changed) and is today or later.',
		'codes_none' => 'No codes were made. Enter how many to make: at least one member, mentor or screen code.',
		'not_found' => 'That item was not found. It may already have been deleted.',
		'db' => 'The database refused the change, so nothing was saved. Try again, and tell the webmaster if it keeps happening.',
	];
}

// Shows the notice from the address (if any) at the top of a screen.
function render_notice(): void {
	if (!isset($_GET['notice'])) {
		return;
	}
	$messages = admin_messages();
	$good = ['saved', 'year_created', 'ended', 'year_deleted', 'session_added', 'cancelled', 'reinstated', 'moved', 'codes_deleted', 'bulk_cancelled', 'bulk_reinstated'];
	$codes = array_filter(explode(',', sanitize_text_field(wp_unslash((string) $_GET['notice']))));
	$a = isset($_GET['a']) ? absint(wp_unslash((string) $_GET['a'])) : 0;
	$b = isset($_GET['b']) ? absint(wp_unslash((string) $_GET['b'])) : 0;

	foreach ($codes as $code) {
		$code = sanitize_key($code);
		if (!isset($messages[$code])) {
			continue;
		}
		// sprintf puts the two numbers into %1$d and %2$d. Messages without them are unchanged.
		$text = sprintf($messages[$code], $a, $b);
		echo '<div class="notice ' . (in_array($code, $good, true) ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
	}
}

// When a form is refused, what was typed is kept here for a few minutes (for
// this user only), so the form can be filled in again instead of emptied. Only
// the form's own fields are kept (dates and names), nothing personal.
function form_key(string $form): string {
	return 'dojo_club_form_' . get_current_user_id() . '_' . $form;
}

function form_keep(string $form, array $values): void {
	set_transient(form_key($form), $values, 10 * MINUTE_IN_SECONDS);
}

// Returns what was kept (and forgets it), or an empty list.
function form_take(string $form): array {
	$values = get_transient(form_key($form));
	delete_transient(form_key($form));
	return is_array($values) ? $values : [];
}

// ---------------------------------------------------------------------------
// The handlers (what each button does)
// ---------------------------------------------------------------------------

// Checks the permission and the nonce, then returns the scope. Stops the
// request if either check fails.
function years_guard(string $nonce_action): string {
	if (!current_user_can(CAP_YEARS)) {
		wp_die('You are not allowed to do this.', 403);
	}
	check_admin_referer($nonce_action);
	return admin_scope();
}

// Reads one posted value as plain text, already unslashed (WordPress adds
// slashes to form data, and wp_unslash takes them off).
function posted(string $key): string {
	return isset($_POST[$key]) && is_string($_POST[$key]) ? trim(wp_unslash($_POST[$key])) : '';
}

// Reads a posted list (such as the halves), unslashed.
function posted_list(string $key): array {
	return isset($_POST[$key]) && is_array($_POST[$key]) ? wp_unslash($_POST[$key]) : [];
}

// New Year (creates the year and its sessions) or edit a year.
function handle_year_save(): void {
	$scope = years_guard('dojo_club_year_save');
	$id = (int) posted('year_id');
	$copy_from = posted('copy_from');

	$raw = [
		'name' => posted('name'),
		'starts_on' => posted('starts_on'),
		'ends_on' => posted('ends_on'),
		'halves' => posted_list('halves'),
		'breaks' => posted_list('breaks'),
	];

	$result = $id > 0 ? year_save($id, $raw) : year_create($raw, $copy_from);
	if ($result['ok']) {
		if ($id > 0) {
			admin_back('dojo-club-end-year', $scope, 'saved');
		}
		admin_back('dojo-club-sessions', $scope, 'year_created', ['a' => $result['created'], 'b' => $result['skipped'], 'year' => $result['id']]);
	}

	// Refused: keep what was typed and show the form again.
	form_keep('year', $raw + ['copy_from' => $copy_from]);
	admin_back('dojo-club-new-year', $scope, implode(',', $result['errors']), ['kept' => 1] + ($id > 0 ? ['edit' => $id] : []));
}
add_action('admin_post_dojo_club_year_save', __NAMESPACE__ . '\\handle_year_save');

// End Year.
function handle_year_end(): void {
	$scope = years_guard('dojo_club_year_end');
	$result = year_end((int) posted('year_id'));
	admin_back('dojo-club-end-year', $scope, $result['ok'] ? 'ended' : implode(',', $result['errors']));
}
add_action('admin_post_dojo_club_year_end', __NAMESPACE__ . '\\handle_year_end');

// Delete a year (and its sessions).
function handle_year_delete(): void {
	$scope = years_guard('dojo_club_year_delete');
	$result = year_delete((int) posted('year_id'), posted('typed_name'));
	admin_back('dojo-club-end-year', $scope, $result['ok'] ? 'year_deleted' : implode(',', $result['errors']));
}
add_action('admin_post_dojo_club_year_delete', __NAMESPACE__ . '\\handle_year_delete');

// ---------------------------------------------------------------------------
// New Year: the screen
// ---------------------------------------------------------------------------

function page_new_year(): void {
	if (!current_user_can(CAP_YEARS)) {
		wp_die('You are not allowed to see this page.', 403);
	}
	$scope = admin_scope();
	$years = years_list();

	// Editing a year? ?edit=ID. If it isn't found, show the "new year" form.
	$editing = isset($_GET['edit']) ? year_get(absint(wp_unslash((string) $_GET['edit']))) : null;

	// What to put in the form: what was typed before a refusal, else the year
	// being edited, else (?from=ID) an earlier year's dates moved forward 52 weeks.
	$values = [];
	if (isset($_GET['kept'])) {
		$values = form_take('year');
	} elseif ($editing !== null) {
		$values = $editing;
	} elseif (isset($_GET['from'])) {
		// ?from=ID, or ?from=live:ID when working in Test data.
		$ref = sanitize_text_field(wp_unslash((string) $_GET['from']));
		[$source_id, $source_scope] = year_ref_parse($ref);
		$source = $source_id > 0 ? year_get($source_id, $source_scope) : null;
		$values = $source === null ? [] : year_shifted_values($source, $ref);
	}

	// Test data may also take its dates from a Live year (never the other way).
	$live_years = $scope === 'test' ? years_list('live') : [];
	// The year the "fill in the form from" link offers: the newest in this scope, else the newest Live one.
	$offer = $years !== [] ? [(string) $years[0]['id'], $years[0]['name']] : ($live_years !== [] ? ['live:' . $live_years[0]['id'], 'Live ' . $live_years[0]['name']] : null);
	?>
	<div class="wrap">
		<h1><?php echo $editing === null ? 'New Year' : 'Edit ' . esc_html($editing['name']); ?></h1>
		<?php render_notice(); ?>
		<?php render_scope_switch('dojo-club-new-year', $scope, $editing === null ? [] : ['edit' => $editing['id']]); ?>

		<?php if ($editing === null) : ?>
			<p>Creates the dojo year <strong>and its sessions</strong>, ready to use. Sessions are on the club day (set on the Settings page: <?php echo esc_html(ucfirst((string) settings_value('weekday'))); ?>), except in breaks, or you can take the dates from an earlier year. One-off sessions are added later, on the Sessions screen.</p>
			<?php if ($offer !== null && !isset($_GET['from']) && !isset($_GET['kept'])) : ?>
				<p><a href="<?php echo esc_url(admin_url_for('dojo-club-new-year', $scope, ['from' => $offer[0]])); ?>">Fill in the form from <?php echo esc_html($offer[1]); ?> (dates moved forward 52 weeks)</a></p>
			<?php endif; ?>
		<?php else : ?>
			<p>Changing a year does not change its sessions. The new dates must still contain all of them.</p>
		<?php endif; ?>

		<?php render_year_form($values, $editing, $years, $live_years, $scope); ?>
	</div>
	<?php
}

// The create / edit form. $values are the field values (see page_new_year).
// $editing is the year being edited, or null for a new year.
function render_year_form(array $values, ?array $editing, array $years, array $live_years, string $scope): void {
	$halves = is_array($values['halves'] ?? null) ? $values['halves'] : [];
	$breaks = is_array($values['breaks'] ?? null) ? $values['breaks'] : [];
	$copy_from = (string) ($values['copy_from'] ?? '0');
	// Always show two half rows, and the existing breaks plus three blank rows.
	// (Blank rows are ignored when saving.)
	while (count($halves) < 2) {
		$halves[] = ['name' => '', 'starts_on' => '', 'ends_on' => ''];
	}
	for ($i = 0; $i < 3; $i++) {
		$breaks[] = ['name' => '', 'starts_on' => '', 'ends_on' => ''];
	}
	?>
	<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
		<input type="hidden" name="action" value="dojo_club_year_save">
		<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
		<input type="hidden" name="year_id" value="<?php echo esc_attr((string) ($editing['id'] ?? 0)); ?>">
		<?php wp_nonce_field('dojo_club_year_save'); ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="year-name">Name</label></th>
				<td><input type="text" id="year-name" name="name" value="<?php echo esc_attr((string) ($values['name'] ?? '')); ?>" maxlength="20" placeholder="2026-27"></td>
			</tr>
			<tr>
				<th scope="row">Year runs</th>
				<td>
					<input type="date" name="starts_on" value="<?php echo esc_attr((string) ($values['starts_on'] ?? '')); ?>"> to
					<input type="date" name="ends_on" value="<?php echo esc_attr((string) ($values['ends_on'] ?? '')); ?>">
				</td>
			</tr>
			<tr>
				<th scope="row">Halves</th>
				<td>
					<?php foreach ($halves as $i => $half) : ?>
						<p>
							<input type="text" name="halves[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr((string) ($half['name'] ?? '')); ?>" placeholder="Name" maxlength="40">
							<input type="date" name="halves[<?php echo (int) $i; ?>][starts_on]" value="<?php echo esc_attr((string) ($half['starts_on'] ?? '')); ?>"> to
							<input type="date" name="halves[<?php echo (int) $i; ?>][ends_on]" value="<?php echo esc_attr((string) ($half['ends_on'] ?? '')); ?>">
						</p>
					<?php endforeach; ?>
					<p class="description">For example: first half, September to Christmas. Second half, Christmas to summer.</p>
				</td>
			</tr>
			<tr>
				<th scope="row">Breaks</th>
				<td>
					<?php foreach ($breaks as $i => $break) : ?>
						<p>
							<input type="text" name="breaks[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr((string) ($break['name'] ?? '')); ?>" placeholder="Name (optional)" maxlength="40">
							<input type="date" name="breaks[<?php echo (int) $i; ?>][starts_on]" value="<?php echo esc_attr((string) ($break['starts_on'] ?? '')); ?>"> to
							<input type="date" name="breaks[<?php echo (int) $i; ?>][ends_on]" value="<?php echo esc_attr((string) ($break['ends_on'] ?? '')); ?>">
						</p>
					<?php endforeach; ?>
					<p class="description">School holidays and closures. No sessions are created on these days. To remove a break, clear its dates and save.</p>
				</td>
			</tr>
			<?php if ($editing === null && ($years !== [] || $live_years !== [])) : ?>
				<tr>
					<th scope="row"><label for="year-copy">Session dates</label></th>
					<td>
						<select id="year-copy" name="copy_from">
							<option value="0">Every <?php echo esc_html((string) settings_value('weekday')); ?> except in breaks</option>
							<?php foreach ($years as $option) : ?>
								<option value="<?php echo esc_attr((string) $option['id']); ?>" <?php selected($copy_from, (string) $option['id']); ?>>Take the dates from <?php echo esc_html($option['name']); ?></option>
							<?php endforeach; ?>
							<?php foreach ($live_years as $option) : ?>
								<option value="live:<?php echo esc_attr((string) $option['id']); ?>" <?php selected($copy_from, 'live:' . $option['id']); ?>>Take the dates from Live year <?php echo esc_html($option['name']); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Taking the dates moves each of that year's sessions forward 52 weeks, so the weekday stays the same. One-off and cancelled sessions are not copied, and dates in this year's breaks are left out.</p>
					</td>
				</tr>
			<?php endif; ?>
		</table>
		<?php submit_button($editing === null ? 'Create year and sessions' : 'Save year'); ?>
	</form>
	<?php
}

// ---------------------------------------------------------------------------
// End Year: the screen
// ---------------------------------------------------------------------------

function page_end_year(): void {
	if (!current_user_can(CAP_YEARS)) {
		wp_die('You are not allowed to see this page.', 403);
	}
	$scope = admin_scope();
	$years = years_list();
	?>
	<div class="wrap">
		<h1>End Year</h1>
		<?php render_notice(); ?>
		<?php render_scope_switch('dojo-club-end-year', $scope); ?>

		<p><strong>End year</strong> archives a year once it has no future sessions left. Cancel or close any that remain first (on the Sessions screen). An ended year no longer accepts one-off sessions. <strong>Delete</strong> removes a year, and all its sessions, that was created by mistake.</p>

		<table class="widefat striped">
			<thead><tr><th>Year</th><th>Dates</th><th>Status</th><th>Sessions</th><th>Actions</th></tr></thead>
			<tbody>
			<?php if ($years === []) : ?>
				<tr><td colspan="5">No years yet in <?php echo esc_html($scope); ?> data. Use New Year to create one.</td></tr>
			<?php endif; ?>
			<?php foreach ($years as $year) : ?>
				<?php
				$counts = year_counts((int) $year['id']);
				$future = $year['status'] === 'active' ? year_open_future((int) $year['id']) : 0;
				?>
				<tr>
					<td><strong><?php echo esc_html($year['name']); ?></strong></td>
					<td><?php echo esc_html($year['starts_on'] . ' to ' . $year['ends_on']); ?></td>
					<td><?php echo esc_html($year['status']); ?></td>
					<td>
						<?php
						$parts = [];
						foreach ($counts as $status => $total) {
							$parts[] = $total . ' ' . $status;
						}
						echo esc_html($parts === [] ? 'none' : implode(', ', $parts));
						?>
						<br><a href="<?php echo esc_url(admin_url_for('dojo-club-sessions', $scope, ['year' => $year['id']])); ?>">Open sessions</a>
					</td>
					<td>
						<a class="button" href="<?php echo esc_url(admin_url_for('dojo-club-new-year', $scope, ['edit' => $year['id']])); ?>">Edit</a>
						<?php if ($year['status'] === 'active' && $future === 0) : ?>
							<?php render_year_button('dojo_club_year_end', 'End year', (int) $year['id'], $scope, 'End this year? It will be archived.'); ?>
						<?php elseif ($future > 0) : ?>
							<span class="description"><?php echo esc_html((string) $future); ?> future session(s) still planned: cancel them to end this year.</span>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display: inline-block;" onsubmit="return confirm('Delete this year and ALL its sessions? This cannot be undone.');">
							<input type="hidden" name="action" value="dojo_club_year_delete">
							<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
							<input type="hidden" name="year_id" value="<?php echo esc_attr((string) $year['id']); ?>">
							<?php wp_nonce_field('dojo_club_year_delete'); ?>
							<input type="text" name="typed_name" placeholder="Type the year name" size="14" maxlength="20" autocomplete="off">
							<button type="submit" class="button">Delete</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}

// One small button form for a year. $confirm is an optional "are you sure?" question.
function render_year_button(string $action, string $label, int $year_id, string $scope, string $confirm = ''): void {
	?>
	<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display: inline-block;"<?php echo $confirm === '' ? '' : ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');"'; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
		<input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
		<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
		<input type="hidden" name="year_id" value="<?php echo esc_attr((string) $year_id); ?>">
		<?php wp_nonce_field($action); ?>
		<button type="submit" class="button"><?php echo esc_html($label); ?></button>
	</form>
	<?php
}
