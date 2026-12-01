<?php
// The "Sessions" screen in wp-admin: the sessions of one dojo year, with
// actions to cancel, reinstate, move, edit and delete (drafts only).
// The logic is in years.php. The buttons work the same way as on the Dojo Year
// screen (see the note at the top of admin-years.php), and share its helpers.

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

// Checks the permission and the nonce, then returns the scope.
function sessions_guard(): string {
	if (!current_user_can(CAP_SESSIONS)) {
		wp_die('You are not allowed to do this.', 403);
	}
	check_admin_referer('dojo_club_session_action');
	return admin_scope();
}

// Every session button posts here. The hidden "do" field says which one was pressed.
function handle_session_action(): void {
	$scope = sessions_guard();
	$id = (int) posted('session_id');
	$year_id = (int) posted('year_id');
	$back = static fn(string $notice) => admin_back('dojo-club-sessions', $scope, $notice, ['year' => $year_id]);

	switch (posted('do')) {
		case 'cancel':
			$result = session_cancel($id, posted('public_message'));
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
					'public_message' => posted('public_message'),
					'start_time' => posted('start_time'),
					'end_time' => posted('end_time'),
					'venue_name' => posted('venue_name'),
				]
			);
			$ok_notice = 'saved';
			break;
		case 'delete':
			$result = session_delete_draft($id);
			$ok_notice = 'deleted';
			break;
		default:
			$result = ['ok' => false, 'errors' => ['not_found']];
			$ok_notice = '';
	}

	$back($result['ok'] ? $ok_notice : implode(',', $result['errors']));
}
add_action('admin_post_dojo_club_session_action', __NAMESPACE__ . '\\handle_session_action');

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

		<?php if ($years === []) : ?>
			<p>No dojo years yet in <?php echo esc_html($scope); ?> data. Create one on the Dojo Year screen first.</p>
		</div>
			<?php
			return;
		endif;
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
		</p>

		<?php $sessions = sessions_for_year((int) $year['id']); ?>
		<?php if ($sessions === []) : ?>
			<p>This year has no sessions yet. Use Generate on the Dojo Year screen.</p>
		<?php else : ?>
			<table class="widefat striped">
				<thead><tr><th>Date</th><th>Status</th><th>Topic</th><th>Public message</th><th>Actions</th></tr></thead>
				<tbody>
				<?php foreach ($sessions as $session) : ?>
					<tr>
						<td><strong><?php echo esc_html(date_obj($session['session_on'])->format('D j M Y')); ?></strong></td>
						<td><?php echo esc_html($session['status']); ?></td>
						<td><?php echo esc_html($session['topic']); ?></td>
						<td><?php echo esc_html($session['public_message']); ?></td>
						<td><?php render_session_actions($session, $scope); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

// The actions for one session, inside a "details" box that opens when clicked.
function render_session_actions(array $session, string $scope): void {
	$status = $session['status'];
	?>
	<details>
		<summary>Actions</summary>

		<?php /* Edit: topic, message, times and venue. Empty times or venue mean "use the club settings". */ ?>
		<?php session_form_open('update', $session, $scope); ?>
			<p><input type="text" name="topic" value="<?php echo esc_attr($session['topic']); ?>" placeholder="Topic" maxlength="120"></p>
			<p><input type="text" name="public_message" value="<?php echo esc_attr($session['public_message']); ?>" placeholder="Public message" maxlength="255"></p>
			<p>
				<input type="time" name="start_time" value="<?php echo esc_attr($session['start_time']); ?>"> to
				<input type="time" name="end_time" value="<?php echo esc_attr($session['end_time']); ?>">
			</p>
			<p><input type="text" name="venue_name" value="<?php echo esc_attr($session['venue_name']); ?>" placeholder="Venue (empty = club settings)" maxlength="120"></p>
			<p><button type="submit" class="button">Save</button></p>
		</form>

		<?php if (in_array($status, ['planned', 'changed'], true)) : ?>
			<?php session_form_open('cancel', $session, $scope); ?>
				<input type="text" name="public_message" placeholder="Reason shown to the public" maxlength="255">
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

		<?php if ($status === 'draft') : ?>
			<?php session_form_open('delete', $session, $scope, 'Delete this draft session?'); ?>
				<button type="submit" class="button">Delete draft</button>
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
