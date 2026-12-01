<?php
// The "Dojo Year" screen in wp-admin: list, create and edit dojo years, then
// Generate year, Confirm year and Copy last year. The logic is in years.php.
// This file also holds a few helpers the Sessions screen shares: the live/test
// switch, the redirect after saving, and the notice messages.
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

// The sentences for the notice and error codes. Sentences only, no personal data.
function admin_messages(): array {
	return [
		'saved' => 'Saved.',
		'generated' => 'Sessions generated.',
		'confirmed' => 'Year confirmed.',
		'copied' => 'Year copied. Check its dates, then click Generate.',
		'cancelled' => 'Session cancelled.',
		'reinstated' => 'Session reinstated.',
		'moved' => 'Session moved.',
		'deleted' => 'Draft session deleted.',
		'year_name' => 'The year name must be 1 to 20 letters, digits, spaces or hyphens, for example 2026-27.',
		'year_dates' => 'Give a valid start and end date for the year.',
		'year_order' => 'The year cannot end before it starts.',
		'year_long' => 'A year can be at most ' . MAX_YEAR_DAYS . ' days long.',
		'year_half' => 'Each half needs a name and a valid start and end date (end not before start).',
		'year_break' => 'Each break needs a valid start and end date (end not before start).',
		'year_exists' => 'A year with that name already exists.',
		'year_archived' => 'That year is archived. Change its status first.',
		'session_state' => 'That cannot be done to a session in its current state.',
		'session_date' => 'Give a valid date.',
		'session_outside' => 'The new date must be inside the dojo year.',
		'session_same' => 'That is already the session date.',
		'session_taken' => 'Another session already uses that date.',
		'session_time' => 'Times must look like 18:30, or be left empty.',
		'not_found' => 'That item was not found.',
		'db' => 'The database refused the change. Nothing was saved.',
	];
}

// Shows the notice from the address (if any) at the top of a screen.
function render_notice(): void {
	if (!isset($_GET['notice'])) {
		return;
	}
	$messages = admin_messages();
	$codes = array_filter(explode(',', sanitize_text_field(wp_unslash((string) $_GET['notice']))));
	$a = isset($_GET['a']) ? absint(wp_unslash((string) $_GET['a'])) : 0;
	$b = isset($_GET['b']) ? absint(wp_unslash((string) $_GET['b'])) : 0;

	foreach ($codes as $code) {
		$code = sanitize_key($code);
		if (!isset($messages[$code])) {
			continue;
		}
		$text = $messages[$code];
		// Two codes carry numbers.
		if ($code === 'generated') {
			$text = 'Sessions generated: ' . $a . ' created, ' . $b . ' already existed.';
		} elseif ($code === 'confirmed') {
			$text = 'Year confirmed: ' . $a . ' session(s) are now planned.';
		}
		$is_good = in_array($code, ['saved', 'generated', 'confirmed', 'copied', 'cancelled', 'reinstated', 'moved', 'deleted'], true);
		echo '<div class="notice ' . ($is_good ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
	}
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

// Create or edit a year.
function handle_year_save(): void {
	$scope = years_guard('dojo_club_year_save');
	$id = (int) posted('year_id');

	$result = year_save(
		$id > 0 ? $id : null,
		[
			'name' => posted('name'),
			'starts_on' => posted('starts_on'),
			'ends_on' => posted('ends_on'),
			'status' => $id > 0 ? posted('status') : 'draft',
			'halves' => posted_list('halves'),
			'breaks' => posted_list('breaks'),
		]
	);
	if ($result['ok']) {
		admin_back('dojo-club-years', $scope, 'saved', ['edit' => $result['id']]);
	}
	admin_back('dojo-club-years', $scope, implode(',', $result['errors']), $id > 0 ? ['edit' => $id] : []);
}
add_action('admin_post_dojo_club_year_save', __NAMESPACE__ . '\\handle_year_save');

// Generate the draft sessions of a year.
function handle_year_generate(): void {
	$scope = years_guard('dojo_club_year_generate');
	$result = year_generate((int) posted('year_id'));
	if ($result['ok']) {
		admin_back('dojo-club-years', $scope, 'generated', ['a' => $result['created'], 'b' => $result['existing']]);
	}
	admin_back('dojo-club-years', $scope, implode(',', $result['errors']));
}
add_action('admin_post_dojo_club_year_generate', __NAMESPACE__ . '\\handle_year_generate');

// Confirm a year (drafts become planned).
function handle_year_confirm(): void {
	$scope = years_guard('dojo_club_year_confirm');
	$result = year_confirm((int) posted('year_id'));
	if ($result['ok']) {
		admin_back('dojo-club-years', $scope, 'confirmed', ['a' => $result['confirmed']]);
	}
	admin_back('dojo-club-years', $scope, implode(',', $result['errors']));
}
add_action('admin_post_dojo_club_year_confirm', __NAMESPACE__ . '\\handle_year_confirm');

// Copy a year into a new draft year.
function handle_year_copy(): void {
	$scope = years_guard('dojo_club_year_copy');
	$result = year_copy((int) posted('year_id'), posted('new_name'));
	if ($result['ok']) {
		admin_back('dojo-club-years', $scope, 'copied', ['edit' => $result['id']]);
	}
	admin_back('dojo-club-years', $scope, implode(',', $result['errors']));
}
add_action('admin_post_dojo_club_year_copy', __NAMESPACE__ . '\\handle_year_copy');

// ---------------------------------------------------------------------------
// The screen
// ---------------------------------------------------------------------------

function page_years(): void {
	if (!current_user_can(CAP_YEARS)) {
		wp_die('You are not allowed to see this page.', 403);
	}
	$scope = admin_scope();
	$years = years_list();

	// Editing a year? ?edit=ID. If it isn't found, show the "new year" form.
	$editing = isset($_GET['edit']) ? year_get(absint(wp_unslash((string) $_GET['edit']))) : null;
	?>
	<div class="wrap">
		<h1>Dojo Year</h1>
		<?php render_notice(); ?>
		<?php render_scope_switch('dojo-club-years', $scope); ?>

		<p>A dojo year has two halves and some breaks. <strong>Generate</strong> makes a draft session for every club day (set on the Settings page: <?php echo esc_html(ucfirst((string) settings_value('weekday'))); ?>) that is not in a break. <strong>Confirm</strong> turns the drafts into planned sessions. Generating again is safe: dates that already have a session are left alone.</p>

		<table class="widefat striped">
			<thead><tr><th>Year</th><th>Dates</th><th>Status</th><th>Sessions</th><th>Actions</th></tr></thead>
			<tbody>
			<?php if ($years === []) : ?>
				<tr><td colspan="5">No years yet in <?php echo esc_html($scope); ?> data. Create one below.</td></tr>
			<?php endif; ?>
			<?php foreach ($years as $year) : ?>
				<?php $counts = year_counts((int) $year['id']); ?>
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
						<?php if ($counts !== []) : ?>
							<br><a href="<?php echo esc_url(admin_url_for('dojo-club-sessions', $scope, ['year' => $year['id']])); ?>">Open sessions</a>
						<?php endif; ?>
					</td>
					<td>
						<a class="button" href="<?php echo esc_url(admin_url_for('dojo-club-years', $scope, ['edit' => $year['id']])); ?>">Edit</a>
						<?php render_year_button('dojo_club_year_generate', 'Generate', (int) $year['id'], $scope); ?>
						<?php if (($counts['draft'] ?? 0) > 0) : ?>
							<?php render_year_button('dojo_club_year_confirm', 'Confirm ' . $counts['draft'] . ' draft(s)', (int) $year['id'], $scope, 'Confirm this year? The draft sessions become planned.'); ?>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display: inline-block;">
							<input type="hidden" name="action" value="dojo_club_year_copy">
							<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
							<input type="hidden" name="year_id" value="<?php echo esc_attr((string) $year['id']); ?>">
							<?php wp_nonce_field('dojo_club_year_copy'); ?>
							<input type="text" name="new_name" placeholder="New year name" size="12" maxlength="20">
							<button type="submit" class="button">Copy</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php echo $editing === null ? 'New year' : 'Edit ' . esc_html($editing['name']); ?></h2>
		<?php render_year_form($editing, $scope); ?>
	</div>
	<?php
}

// One small button form for a year (Generate or Confirm). $confirm is an
// optional "are you sure?" question.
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

// The create / edit form. $year is the year being edited, or null for a new one.
function render_year_form(?array $year, string $scope): void {
	$halves = $year['halves'] ?? [];
	$breaks = $year['breaks'] ?? [];
	// Always show two half rows, and the existing breaks plus three blank rows.
	// (Blank rows are ignored when saving. Save again to get more blank rows.)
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
		<input type="hidden" name="year_id" value="<?php echo esc_attr((string) ($year['id'] ?? 0)); ?>">
		<?php wp_nonce_field('dojo_club_year_save'); ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="year-name">Name</label></th>
				<td><input type="text" id="year-name" name="name" value="<?php echo esc_attr($year['name'] ?? ''); ?>" maxlength="20" placeholder="2026-27"></td>
			</tr>
			<tr>
				<th scope="row">Year runs</th>
				<td>
					<input type="date" name="starts_on" value="<?php echo esc_attr($year['starts_on'] ?? ''); ?>"> to
					<input type="date" name="ends_on" value="<?php echo esc_attr($year['ends_on'] ?? ''); ?>">
				</td>
			</tr>
			<?php if ($year !== null) : ?>
				<tr>
					<th scope="row"><label for="year-status">Status</label></th>
					<td>
						<select id="year-status" name="status">
							<?php foreach (YEAR_STATUSES as $status) : ?>
								<option value="<?php echo esc_attr($status); ?>" <?php selected($year['status'], $status); ?>><?php echo esc_html($status); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
			<?php endif; ?>
			<tr>
				<th scope="row">Halves</th>
				<td>
					<?php foreach ($halves as $i => $half) : ?>
						<p>
							<input type="text" name="halves[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr($half['name']); ?>" placeholder="Name" maxlength="40">
							<input type="date" name="halves[<?php echo (int) $i; ?>][starts_on]" value="<?php echo esc_attr($half['starts_on']); ?>"> to
							<input type="date" name="halves[<?php echo (int) $i; ?>][ends_on]" value="<?php echo esc_attr($half['ends_on']); ?>">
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
							<input type="text" name="breaks[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr($break['name']); ?>" placeholder="Name (optional)" maxlength="40">
							<input type="date" name="breaks[<?php echo (int) $i; ?>][starts_on]" value="<?php echo esc_attr($break['starts_on']); ?>"> to
							<input type="date" name="breaks[<?php echo (int) $i; ?>][ends_on]" value="<?php echo esc_attr($break['ends_on']); ?>">
						</p>
					<?php endforeach; ?>
					<p class="description">School holidays and closures. No sessions are generated on these days. To remove a break, clear its dates and save.</p>
				</td>
			</tr>
		</table>
		<?php submit_button($year === null ? 'Create year' : 'Save year'); ?>
	</form>
	<?php
}
