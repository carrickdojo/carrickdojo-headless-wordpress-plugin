<?php
// The "Sessions" screen in wp-admin: the sessions of one dojo year, with
// actions to cancel, reinstate, move and edit them (one at a time, or several
// at once), and a form to add a one-off session.
// The logic is in years.php. The buttons work the same way as on the New Year
// and End Year screens (see the note at the top of admin-years.php), and share
// its helpers.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// Checks the permission and the nonce, then returns the scope.
function sessions_guard(string $nonce_action): string {
	if (!current_user_can(CAP_SESSIONS)) {
		wp_die('You are not allowed to do this.', 403);
	}
	check_admin_referer($nonce_action);
	return admin_scope();
}

// Every single-session button posts here. The hidden "do" field says which one was pressed.
function handle_session_action(): void {
	$scope = sessions_guard('dojo_club_session_action');
	$id = (int) posted('session_id');
	$year_id = (int) posted('year_id');

	switch (posted('do')) {
		case 'cancel':
			$result = session_cancel($id);
			$ok_notice = 'cancelled';
			break;
		case 'reinstate':
			$result = session_reinstate($id);
			$ok_notice = 'reinstated';
			break;
		case 'move':
			$result = session_move($id, posted('new_date'));
			$ok_notice = 'moved';
			break;
		case 'update':
			$result = session_update(
				$id,
				[
					'topic' => posted('topic'),
					'start_time' => posted('start_time'),
					'end_time' => posted('end_time'),
					'venue_name' => posted('venue_name'),
				]
			);
			$ok_notice = 'saved';
			break;
		default:
			$result = ['ok' => false, 'errors' => ['not_found']];
			$ok_notice = '';
	}

	admin_back('dojo-club-sessions', $scope, $result['ok'] ? $ok_notice : implode(',', $result['errors']), ['year' => $year_id]);
}
add_action('admin_post_dojo_club_session_action', __NAMESPACE__ . '\\handle_session_action');

// "Cancel selected" and "Reinstate selected": the ticked sessions are posted as ids[].
function handle_session_bulk(): void {
	$scope = sessions_guard('dojo_club_session_bulk');
	$year_id = (int) posted('year_id');
	$ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', wp_unslash($_POST['ids'])) : [];
	$do = posted('do') === 'cancel' ? 'cancel' : 'reinstate';

	if ($ids === []) {
		admin_back('dojo-club-sessions', $scope, 'bulk_none', ['year' => $year_id]);
	}
	$result = sessions_bulk($ids, $do);
	admin_back('dojo-club-sessions', $scope, $do === 'cancel' ? 'bulk_cancelled' : 'bulk_reinstated', ['year' => $year_id, 'a' => $result['done'], 'b' => $result['skipped']]);
}
add_action('admin_post_dojo_club_session_bulk', __NAMESPACE__ . '\\handle_session_bulk');

// "Add one-off session". The form chooses Real or Test, which is the scope the
// session is saved in (a Test session needs an active Test year).
function handle_session_add(): void {
	if (!current_user_can(CAP_SESSIONS)) {
		wp_die('You are not allowed to do this.', 403);
	}
	check_admin_referer('dojo_club_session_add');
	// The screen the person is on, to come back to if the add is refused. The
	// session's own scope is the Real / Test choice, which can differ.
	$screen_scope = admin_scope();
	$session_scope = posted('session_scope') === 'test' ? 'test' : 'live';
	scope_set($session_scope);

	$raw = [
		'date' => posted('date'),
		'topic' => posted('topic'),
		'start_time' => posted('start_time'),
		'end_time' => posted('end_time'),
		'venue_name' => posted('venue_name'),
	];
	$result = session_add_oneoff($raw);
	if ($result['ok']) {
		admin_back('dojo-club-sessions', $session_scope, 'session_added', ['year' => $result['year_id']]);
	}

	// Refused: stay on the same screen, with the form open and what was typed kept.
	// A missing year gets a message that says which data (Live or Test) lacks one.
	$errors = array_map(static fn(string $code): string => $code === 'oneoff_no_year' ? 'oneoff_no_year_' . $session_scope : $code, $result['errors']);
	form_keep('oneoff', $raw + ['session_scope' => $session_scope]);
	admin_back('dojo-club-sessions', $screen_scope, implode(',', $errors), ['kept' => 1, 'year' => (int) posted('year_id')]);
}
add_action('admin_post_dojo_club_session_add', __NAMESPACE__ . '\\handle_session_add');

// The screen.
function page_sessions(): void {
	if (!current_user_can(CAP_SESSIONS)) {
		wp_die('You are not allowed to see this page.', 403);
	}
	$scope = admin_scope();
	$years = years_list();

	// Which year? ?year=ID, otherwise the newest one.
	$year = null;
	if (isset($_GET['year'])) {
		$year = year_get(absint(wp_unslash((string) $_GET['year'])));
	}
	if ($year === null && $years !== []) {
		$year = $years[0];
	}
	?>
	<div class="wrap">
		<h1>Sessions</h1>
		<?php render_notice(); ?>
		<?php render_scope_switch('dojo-club-sessions', $scope); ?>

		<?php if ($year === null) : ?>
			<p>No dojo years yet in <?php echo esc_html($scope); ?> data. Create one on the New Year screen first.</p>
		</div>
			<?php
			return;
		endif;

		// The filters: when (upcoming or past) and type (regular or one-off), kept in the address.
		$when = isset($_GET['when']) ? sanitize_key(wp_unslash((string) $_GET['when'])) : 'upcoming';
		$when = in_array($when, ['upcoming', 'past', 'all'], true) ? $when : 'upcoming';
		$kind = isset($_GET['kind']) ? sanitize_key(wp_unslash((string) $_GET['kind'])) : 'all';
		$kind = in_array($kind, ['all', 'regular', 'oneoff'], true) ? $kind : 'all';
		$today = club_today();

		$all = sessions_for_year((int) $year['id']);

		// The next session that is still on.
		$next = null;
		foreach ($all as $row) {
			if ($row['session_on'] >= $today && $row['status'] !== 'cancelled') {
				$next = $row;
				break;
			}
		}

		$sessions = array_values(
			array_filter(
				$all,
				static function (array $row) use ($when, $kind, $today): bool {
					if ($when === 'upcoming' && $row['session_on'] < $today) {
						return false;
					}
					if ($when === 'past' && $row['session_on'] >= $today) {
						return false;
					}
					if ($kind === 'regular' && (int) $row['is_oneoff'] === 1) {
						return false;
					}
					return !($kind === 'oneoff' && (int) $row['is_oneoff'] !== 1);
				}
			)
		);
		$self = static fn(array $args): string => admin_url_for('dojo-club-sessions', $scope, array_merge(['year' => $year['id'], 'when' => $when, 'kind' => $kind], $args));
		?>

		<p>
			Year:
			<?php foreach ($years as $option) : ?>
				<?php if ((int) $option['id'] === (int) $year['id']) : ?>
					<strong><?php echo esc_html($option['name']); ?></strong>
				<?php else : ?>
					<a href="<?php echo esc_url(admin_url_for('dojo-club-sessions', $scope, ['year' => $option['id']])); ?>"><?php echo esc_html($option['name']); ?></a>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php echo $year['status'] === 'archived' ? ' (ended)' : ''; ?>
		</p>

		<p>
			<?php echo $next === null ? 'No session coming up in this year.' : 'Next session: <strong>' . esc_html(date_obj($next['session_on'])->format('D j M Y')) . '</strong>.'; // phpcs:ignore WordPress.Security.EscapeOutput ?>
		</p>

		<p>
			Show:
			<?php foreach (['upcoming' => 'Upcoming', 'past' => 'Past', 'all' => 'All dates'] as $key => $label) : ?>
				<?php echo $key === $when ? '<strong>' . esc_html($label) . '</strong>' : '<a href="' . esc_url($self(['when' => $key])) . '">' . esc_html($label) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php endforeach; ?>
			&middot;
			<?php foreach (['all' => 'All types', 'regular' => 'Regular', 'oneoff' => 'One-off'] as $key => $label) : ?>
				<?php echo $key === $kind ? '<strong>' . esc_html($label) . '</strong>' : '<a href="' . esc_url($self(['kind' => $key])) . '">' . esc_html($label) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php endforeach; ?>
		</p>

		<?php render_oneoff_form($scope, (int) $year['id']); ?>

		<?php if ($sessions === []) : ?>
			<p>No sessions to show for this choice.</p>
		<?php else : ?>
			<?php /* The bulk form is empty on purpose: the ticks and the two buttons below point at it with form="bulk". The row forms inside the table can't be nested in it. */ ?>
			<form id="bulk" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="dojo_club_session_bulk">
				<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
				<input type="hidden" name="year_id" value="<?php echo esc_attr((string) $year['id']); ?>">
				<?php wp_nonce_field('dojo_club_session_bulk'); ?>
			</form>
			<p>
				<button type="submit" form="bulk" name="do" value="cancel" class="button" onclick="return confirm('Cancel the ticked sessions?');">Cancel ticked</button>
				<button type="submit" form="bulk" name="do" value="reinstate" class="button">Reinstate ticked</button>
			</p>

			<table class="widefat striped">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" onclick="for (const box of document.getElementsByName('ids[]')) { box.checked = this.checked; }" aria-label="Tick all"></td>
						<th>Date</th><th>Status</th><th>Time</th><th>Venue</th><th>Topic</th><th>Actions</th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ($sessions as $session) : ?>
					<?php $shown = session_public($session); ?>
					<tr>
						<th scope="row" class="check-column"><input type="checkbox" form="bulk" name="ids[]" value="<?php echo esc_attr((string) $session['id']); ?>" aria-label="Tick this session"></th>
						<td>
							<strong><?php echo esc_html(date_obj($session['session_on'])->format('D j M Y')); ?></strong>
							<?php echo (int) $session['is_oneoff'] === 1 ? '<br><span class="description">one-off</span>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?>
						</td>
						<td><?php echo esc_html($session['status']); ?></td>
						<td><?php echo esc_html($shown['start_time'] . ($shown['end_time'] !== '' ? ' to ' . $shown['end_time'] : '')); ?></td>
						<td><?php echo esc_html($shown['venue']); ?></td>
						<td><?php echo esc_html($session['topic']); ?></td>
						<td><?php render_session_actions($session, $shown, $scope); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

// The "Add one-off session" form, folded away until it is needed. The time and
// venue fields start with the club's defaults. After a refusal it is open again
// with what was typed.
function render_oneoff_form(string $scope, int $year_id): void {
	$settings = settings_get();
	$kept = isset($_GET['kept']) ? form_take('oneoff') : [];
	$value = static fn(string $key, string $default = ''): string => (string) ($kept[$key] ?? $default);
	?>
	<details <?php echo $kept === [] ? '' : 'open'; ?> style="margin: 12px 0;">
		<summary class="button">Add one-off session</summary>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 8px;">
			<input type="hidden" name="action" value="dojo_club_session_add">
			<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
			<input type="hidden" name="year_id" value="<?php echo esc_attr((string) $year_id); ?>">
			<?php wp_nonce_field('dojo_club_session_add'); ?>
			<p>
				<label>Date <input type="date" name="date" value="<?php echo esc_attr($value('date')); ?>"></label>
				Kind:
				<?php $chosen = $value('session_scope', $scope); ?>
				<label><input type="radio" name="session_scope" value="live" <?php checked($chosen, 'live'); ?>> Real</label>
				<label><input type="radio" name="session_scope" value="test" <?php checked($chosen, 'test'); ?>> Test</label>
			</p>
			<p>
				<input type="time" name="start_time" value="<?php echo esc_attr($value('start_time', (string) $settings['start_time'])); ?>"> to
				<input type="time" name="end_time" value="<?php echo esc_attr($value('end_time', (string) $settings['end_time'])); ?>">
			</p>
			<p><input type="text" name="venue_name" value="<?php echo esc_attr($value('venue_name', (string) $settings['venue_name'])); ?>" placeholder="Venue" maxlength="120" class="regular-text"></p>
			<p><input type="text" name="topic" value="<?php echo esc_attr($value('topic')); ?>" placeholder="Topic (optional)" maxlength="120" class="regular-text"></p>
			<p class="description">The date must be inside an active dojo year. A Test session needs an active Test year (New Year, with Test data showing).</p>
			<p><button type="submit" class="button button-primary">Add session</button></p>
		</form>
	</details>
	<?php
}

// The actions for one session, inside a "details" box that opens when clicked.
// $shown is the session as the club site sees it, so the fields start with the
// club's defaults for any time or venue the session doesn't set itself.
function render_session_actions(array $session, array $shown, string $scope): void {
	$status = $session['status'];
	?>
	<details>
		<summary>Actions</summary>

		<?php /* Edit: topic, times and venue. A value equal to the club default is saved as "use the club settings". */ ?>
		<?php session_form_open('update', $session, $scope); ?>
			<p><input type="text" name="topic" value="<?php echo esc_attr($session['topic']); ?>" placeholder="Topic" maxlength="120"></p>
			<p>
				<input type="time" name="start_time" value="<?php echo esc_attr($shown['start_time']); ?>"> to
				<input type="time" name="end_time" value="<?php echo esc_attr($shown['end_time']); ?>">
			</p>
			<p><input type="text" name="venue_name" value="<?php echo esc_attr($shown['venue']); ?>" placeholder="Venue" maxlength="120"></p>
			<p><button type="submit" class="button">Save</button></p>
		</form>

		<?php if (in_array($status, ['planned', 'changed'], true)) : ?>
			<?php session_form_open('cancel', $session, $scope, 'Cancel this session?'); ?>
				<button type="submit" class="button">Cancel session</button>
			</form>
		<?php endif; ?>

		<?php if ($status === 'cancelled') : ?>
			<?php session_form_open('reinstate', $session, $scope); ?>
				<button type="submit" class="button">Reinstate</button>
			</form>
		<?php endif; ?>

		<?php if ($status !== 'cancelled') : ?>
			<?php session_form_open('move', $session, $scope); ?>
				<input type="date" name="new_date">
				<button type="submit" class="button">Move to this date</button>
			</form>
		<?php endif; ?>
	</details>
	<?php
}

// Opens a small form for one session action (the caller closes it with </form>).
function session_form_open(string $do, array $session, string $scope, string $confirm = ''): void {
	?>
	<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin: 6px 0;"<?php echo $confirm === '' ? '' : ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');"'; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
		<input type="hidden" name="action" value="dojo_club_session_action">
		<input type="hidden" name="do" value="<?php echo esc_attr($do); ?>">
		<input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
		<input type="hidden" name="session_id" value="<?php echo esc_attr((string) $session['id']); ?>">
		<input type="hidden" name="year_id" value="<?php echo esc_attr((string) $session['year_id']); ?>">
		<?php wp_nonce_field('dojo_club_session_action'); ?>
	<?php
}
