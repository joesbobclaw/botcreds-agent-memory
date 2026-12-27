<?php
/** Administrator inspection and deliberate processing/review/application. Uses the same handlers as API agents. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Botcreds_Memory_Suggestions {
	public static function menu(): void {
		add_submenu_page( 'botcreds-memory-entries', __( 'Suggestions', 'botcreds-agent-memory' ), __( 'Suggestions', 'botcreds-agent-memory' ), 'manage_options', 'botcreds-memory-suggestions', array( __CLASS__, 'render' ) );
	}
	private static function request( array $params ): WP_REST_Request {
		$request = new WP_REST_Request(); foreach ( $params as $key => $value ) { $request->set_param( $key, $value ); } return $request;
	}
	private static function result( $response ) {
		if ( is_wp_error( $response ) ) { return $response; } return $response->get_data();
	}
	private static function scopes(): array {
		$grants = get_option( Botcreds_Memory_Archive::SCOPES, array() ); if ( ! is_array( $grants ) ) { return array(); }
		return array_values( array_filter( array_keys( $grants ), function ( $scope ) { return Botcreds_Memory_Archive::authorized( $scope ); } ) );
	}
	/** All actions require admin capability and the dashboard nonce; native handlers enforce archive enrollment too. */
	public static function dispatch( array $input ) {
		if ( ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'suggestions_forbidden', 'Administrator access required.' ); }
		if ( ! isset( $input['_wpnonce'] ) || ! is_string( $input['_wpnonce'] ) || ! wp_verify_nonce( $input['_wpnonce'], 'botcreds_memory_suggestions' ) ) { return new WP_Error( 'suggestions_nonce', 'The form expired. Reload before trying again.' ); }
		$scope = $input['scope'] ?? null; if ( ! Botcreds_Memory_Archive::valid_scope( $scope ) ) { return new WP_Error( 'suggestions_scope', 'Select a valid archive scope.' ); }
		$action = $input['memory_action'] ?? ''; $request = self::request( array( 'scope' => $scope ) );
		$permission = Botcreds_Memory_Archive::permission( $request ); if ( is_wp_error( $permission ) ) { return $permission; }
		if ( 'generate' === $action ) {
			if ( ( $input['generation_authorized'] ?? '' ) !== 'yes' ) { return new WP_Error( 'suggestions_consent', 'Confirm selected-source export and potentially billable generation.' ); }
			$ticket = $input['ticket'] ?? '';
			if ( ! is_string( $ticket ) || ! preg_match( '/\A[a-f0-9-]{36}\z/', $ticket ) ) { return new WP_Error( 'suggestions_ticket', 'Reload to obtain a generation ticket.' ); }
			$selection = $input['selected'] ?? array(); if ( ! is_array( $selection ) || ! $selection || count( $selection ) > 10 ) { return new WP_Error( 'suggestions_selection', 'Select one to ten original messages.' ); }
			$refs = array(); foreach ( $selection as $value ) { if ( ! is_string( $value ) || strlen( $value ) > 2048 ) { return new WP_Error( 'suggestions_selection', 'Invalid selection.' ); } $refs[] = json_decode( $value, true ); }
			// Atomic, content-free receipt prevents refresh/double-submit from repeating a possibly paid call. Never retry this ticket automatically.
			$ticket_key = 'botcreds_memory_preview_ticket_' . hash( 'sha256', get_current_user_id() . ':' . $ticket );
			if ( ! add_option( $ticket_key, time(), '', false ) ) { return new WP_Error( 'suggestions_already_submitted', 'This generation was already submitted. No automatic retry. Reload and deliberately start a new request only if needed.' ); }
			$request = self::request( array( 'scope' => $scope, 'provider' => $input['provider'] ?? '', 'model' => $input['model'] ?? '', 'references' => $refs, 'export_reviewed' => true, 'generation_authorized' => true ) );
			return self::result( Botcreds_Memory_Native_Processor::preview( $request ) );
		}
		if ( 'save' === $action ) {
			$json = $input['record'] ?? ''; if ( ! is_string( $json ) || strlen( $json ) > 65536 ) { return new WP_Error( 'suggestions_record', 'Invalid proposal.' ); }
			return self::result( Botcreds_Memory_Proposals::create( self::request( array( 'scope' => $scope, 'record' => json_decode( $json, true ) ) ) ) );
		}
		$id = $input['proposal_id'] ?? ''; $request->set_param( 'proposal_id', $id );
		$detail = self::result( Botcreds_Memory_Proposals::retrieve( $request ) ); if ( is_wp_error( $detail ) ) { return $detail; }
		$revision = $input['review_revision'] ?? '';
		if ( ! is_string( $revision ) || ! ctype_digit( $revision ) || strlen( $revision ) > 10 || (int) $revision !== $detail['review_revision'] ) { return new WP_Error( 'suggestions_stale', 'The review changed. Reload before acting.' ); }
		if ( 'approve' === $action || 'dismiss' === $action ) {
			$request->set_param( 'expected_revision', (int) $revision ); $request->set_param( 'status', 'approve' === $action ? 'accepted' : 'rejected' ); $request->set_param( 'note', $input['note'] ?? '' );
			return self::result( Botcreds_Memory_Proposals::review( $request ) );
		}
		if ( 'revise' === $action ) {
			$request->set_param( 'revision_id', $input['revision_id'] ?? '' ); $request->set_param( 'expected_payload_hash', $detail['payload_hash'] ); $request->set_param( 'statement', $input['statement'] ?? '' ); $request->set_param( 'rationale', $input['rationale'] ?? '' );
			return self::result( Botcreds_Memory_Proposals::revise( $request ) );
		}
		if ( 'apply' === $action ) {
			$request->set_param( 'expected_review_revision', (int) $revision ); $request->set_param( 'replaces', $input['replaces'] ?? '' ); $request->set_param( 'shared_store_authorized', ( $input['shared_store_authorized'] ?? '' ) === 'yes' );
			return self::result( Botcreds_Memory_Applications::apply( $request ) );
		}
		return new WP_Error( 'suggestions_action', 'Unknown action.' );
	}
	private static function start_form( string $scope, string $action, array $fields = array() ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=botcreds-memory-suggestions' ) ) . '">';
		wp_nonce_field( 'botcreds_memory_suggestions' );
		foreach ( array_merge( array( 'scope' => $scope, 'memory_action' => $action ), $fields ) as $key => $value ) { echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">'; }
	}
	/** Display the useful statement, not the machine-readable storage envelope. */
	private static function memory_text( string $value ): string {
		$decoded = json_decode( $value, true ); return is_array( $decoded ) && is_string( $decoded['statement'] ?? null ) ? $decoded['statement'] : $value;
	}
	private static function detail( string $scope, array $detail ): void {
		$r = $detail['record']; $id = $r['proposal_id']; $fields = array( 'proposal_id' => $id, 'review_revision' => $detail['review_revision'] );
		echo '<article class="card" style="max-width:900px"><h3>' . esc_html( ucfirst( $r['kind'] ) . ': ' . $r['topic'] ) . '</h3><p>' . esc_html( $r['statement'] ) . '</p><p><strong>' . esc_html__( 'Why keep it:', 'botcreds-agent-memory' ) . '</strong> ' . esc_html( $r['rationale'] ) . '</p>';
		$status_labels = array( 'pending' => 'Pending review', 'accepted' => 'Approved', 'rejected' => 'Dismissed' );
		echo '<p>' . esc_html( ( $status_labels[ $detail['status'] ] ?? $detail['status'] ) . ' · ' . $detail['created_at'] . ' UTC' ) . '</p><details><summary>' . esc_html__( 'Suggestion provenance', 'botcreds-agent-memory' ) . '</summary><p>' . esc_html( $r['producer']['name'] . '/' . $r['producer']['version'] . ' · ' . $id ) . '</p></details>';
		echo '<details><summary>' . esc_html__( 'Original evidence and recorded reasoning', 'botcreds-agent-memory' ) . '</summary>';
		foreach ( $r['evidence'] as $ref ) {
			$params = array_merge( $ref, array( 'scope' => $scope ) ); unset( $params['quote'] );
			$url = add_query_arg( array( 'page' => 'botcreds-memory-suggestions', 'scope' => $scope, 'source_event' => $ref['event_id'], 'source_session' => $ref['session_id'], 'source_name' => $ref['source'], 'source_hash' => $ref['content_hash'] ), admin_url( 'admin.php' ) );
			$original = Botcreds_Memory_Archive::passage( self::request( $params ) ); $occurred = '';
			if ( ! is_wp_error( $original ) ) { foreach ( $original->get_data()['events'] as $item ) { if ( $item['event']['event_id'] === $ref['event_id'] ) { $occurred = $item['event']['occurred_at']; } } }
			echo '<blockquote>' . esc_html( $ref['quote'] ) . '</blockquote><p>' . esc_html( $occurred . ' · ' . $ref['source'] . ' / ' . $ref['session_id'] ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'View original conversation', 'botcreds-agent-memory' ) . '</a></p>';
		}
		echo '<p>' . esc_html__( 'Quotes are verified. Their truth, completeness and usefulness still require judgment.', 'botcreds-agent-memory' ) . '</p></details>';
		echo '<details><summary>' . esc_html__( 'Related suggestions and possible conflicts', 'botcreds-agent-memory' ) . '</summary><ul>';
		foreach ( $detail['alternatives']['items'] as $other ) { echo '<li>' . esc_html( $other['statement'] ?? $other['proposal_id'] ) . '<br><small>' . esc_html( 'exact_content_duplicate' === $other['relation'] ? 'Same content' : 'Different content: review before replacing' ) . '</small></li>'; }
		foreach ( $r['links'] as $link ) { echo '<li>' . esc_html( $link['proposal_id'] . ': ' . $link['type'] ) . '</li>'; }
		echo '</ul><p>' . esc_html__( 'Same-topic suggestions are review signals, not automatically detected contradictions.', 'botcreds-agent-memory' ) . '</p>';
		$current_topic = Botcreds_Memory_DB::get_by_key( Botcreds_Memory_Applications::key( $scope, $r['topic'] ), true );
		if ( $current_topic ) { echo '<h4>' . esc_html__( 'Current managed memory for this topic', 'botcreds-agent-memory' ) . '</h4><pre style="white-space:pre-wrap">' . esc_html( self::memory_text( $current_topic['value'] ) ) . '</pre>'; }
		else { echo '<p>' . esc_html__( 'No current managed memory for this topic. Other manually saved memories are not automatically checked for conflicts.', 'botcreds-agent-memory' ) . '</p>'; }
		echo '</details>';
		if ( $r['files'] ) { echo '<details><summary>' . esc_html__( 'Proposed Skill files (never installed or executed)', 'botcreds-agent-memory' ) . '</summary>'; foreach ( $r['files'] as $file ) { echo '<h4>' . esc_html( $file['path'] ) . '</h4><pre>' . esc_html( $file['text'] ) . '</pre>'; } echo '</details>'; }
		$app = Botcreds_Memory_Applications::receipt( $scope, $id );
		if ( $app ) { $entry = Botcreds_Memory_DB::get_by_key( $app['memory_key'], true ); $current = $entry && hash_equals( $app['value_hash'], hash( 'sha256', $entry['value'] ) ); echo '<p><strong>' . esc_html( $current ? 'Applied: current shared memory' : 'Previously applied: replaced or deleted' ) . '</strong></p><details><summary>' . esc_html__( 'Stored memory identifier', 'botcreds-agent-memory' ) . '</summary><code style="overflow-wrap:anywhere">' . esc_html( $app['memory_key'] ) . '</code></details>'; }
		if ( ! $app ) { foreach ( array( 'approve' => __( 'Approve suggestion', 'botcreds-agent-memory' ), 'dismiss' => __( 'Dismiss', 'botcreds-agent-memory' ) ) as $action => $label ) { self::start_form( $scope, $action, $fields ); echo '<label>' . esc_html__( 'Review note', 'botcreds-agent-memory' ) . ' <input name="note" maxlength="2048"></label> '; submit_button( $label, 'secondary', 'submit', false ); echo '</form>'; } }
		if ( ! $app && 'accepted' === $detail['status'] && 'skill' !== $r['kind'] ) {
			$key = Botcreds_Memory_Applications::key( $scope, $r['topic'] ); $current = Botcreds_Memory_DB::get_by_key( $key, true ); $previous = $current ? json_decode( $current['value'], true ) : null;
			echo '<h4>' . esc_html__( 'Apply to current memory', 'botcreds-agent-memory' ) . '</h4>';
			if ( $current ) { echo '<p>' . esc_html__( 'Current memory to replace:', 'botcreds-agent-memory' ) . '</p><pre style="white-space:pre-wrap">' . esc_html( self::memory_text( $current['value'] ) ) . '</pre>'; }
			self::start_form( $scope, 'apply', array_merge( $fields, array( 'replaces' => is_array( $previous ) ? ( $previous['proposal_id'] ?? '' ) : '' ) ) );
			echo '<p><label><input type="checkbox" name="shared_store_authorized" value="yes" required> ' . esc_html__( 'Publish this statement to the shared memory store. Its readers may differ from this archive scope. Replaces the displayed topic memory, if any. Deleting its source removes managed derived memory; it never restores an older decision.', 'botcreds-agent-memory' ) . '</label></p>';
			submit_button( __( 'Apply approved memory', 'botcreds-agent-memory' ), 'primary', 'submit', false ); echo '</form>';
		}
		echo '<details><summary>' . esc_html__( 'Revise as a new suggestion', 'botcreds-agent-memory' ) . '</summary>'; self::start_form( $scope, 'revise', array_merge( $fields, array( 'revision_id' => 'revision-' . wp_generate_uuid4() ) ) );
		echo '<p><label>' . esc_html__( 'Proposed memory', 'botcreds-agent-memory' ) . '<br><textarea class="large-text" name="statement" rows="3" required>' . esc_textarea( $r['statement'] ) . '</textarea></label></p><p><label>' . esc_html__( 'Why keep it', 'botcreds-agent-memory' ) . '<br><textarea class="large-text" name="rationale" rows="2" required>' . esc_textarea( $r['rationale'] ) . '</textarea></label></p>';
		submit_button( __( 'Save revision for review', 'botcreds-agent-memory' ), 'secondary', 'submit', false ); echo '</form></details></article>';
	}
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Not allowed.', 'botcreds-agent-memory' ), 403 ); }
		// Read-only selection; action fields are validated by dispatch after nonce verification.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- dispatch verifies the dashboard nonce before executing any action.
		$input = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ? wp_unslash( $_POST ) : array();
		$scope = $input['scope'] ?? ( isset( $_GET['scope'] ) && is_string( $_GET['scope'] ) ? wp_unslash( $_GET['scope'] ) : '' );
		$after = isset( $_GET['after'] ) && is_string( $_GET['after'] ) ? sanitize_text_field( wp_unslash( $_GET['after'] ) ) : '0';
		if ( ! ctype_digit( $after ) || strlen( $after ) > 18 ) { $after = '0'; }
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$scopes = self::scopes(); if ( ! in_array( $scope, $scopes, true ) ) { $scope = $scopes[0] ?? ''; }
		echo '<div class="wrap"><h1>' . esc_html__( 'Memory Suggestions', 'botcreds-agent-memory' ) . '</h1><p>' . esc_html__( 'Generate from selected original conversations, review suggestions, then deliberately apply useful facts or decisions. Approval alone never changes active memory.', 'botcreds-agent-memory' ) . '</p>';
		if ( ! $scopes ) { echo '<div class="notice notice-info"><p>' . esc_html__( 'No archive scope is enrolled for your account. A host administrator must enroll your WordPress user with: wp agent-memory archive-scope project/name USER_ID. Existing curated entries are not original conversation archives.', 'botcreds-agent-memory' ) . '</p></div></div>'; return; }
		echo '<form method="get"><input type="hidden" name="page" value="botcreds-memory-suggestions"><label>' . esc_html__( 'Archive scope', 'botcreds-agent-memory' ) . ' <select name="scope">'; foreach ( $scopes as $s ) { echo '<option value="' . esc_attr( $s ) . '" ' . selected( $s, $scope, false ) . '>' . esc_html( $s ) . '</option>'; } echo '</select></label> '; submit_button( __( 'Open scope', 'botcreds-agent-memory' ), 'secondary', 'submit', false ); echo '</form>';
		try {
			// Read-only original viewer remains inside the authenticated, enrolled dashboard.
			// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( isset( $_GET['source_event'], $_GET['source_session'], $_GET['source_name'], $_GET['source_hash'] ) ) {
				$source_params = array( 'scope' => $scope, 'event_id' => wp_unslash( $_GET['source_event'] ), 'session_id' => wp_unslash( $_GET['source_session'] ), 'source' => wp_unslash( $_GET['source_name'] ), 'content_hash' => wp_unslash( $_GET['source_hash'] ) );
				$source_request = self::request( $source_params ); $permission = Botcreds_Memory_Archive::permission( $source_request );
				$passage = is_wp_error( $permission ) ? $permission : Botcreds_Memory_Archive::passage( $source_request );
				if ( is_wp_error( $passage ) ) { echo '<p>' . esc_html( $passage->get_error_message() ) . '</p>'; }
				else { echo '<h2>' . esc_html__( 'Original conversation passage', 'botcreds-agent-memory' ) . '</h2>'; foreach ( $passage->get_data()['events'] as $item ) { echo '<p>' . esc_html( $item['event']['occurred_at'] . ' · ' . $item['event']['type'] ) . '</p><pre style="white-space:pre-wrap">' . esc_html( $item['event']['content'] ) . '</pre>'; } }
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( $input ) {
				$result = self::dispatch( $input );
				if ( ! user_can( get_current_user_id(), 'manage_options' ) ) { throw new RuntimeException( 'Administrator permission revoked.' ); }
				if ( is_wp_error( $result ) ) { echo '<div class="notice notice-error"><p>' . esc_html( $result->get_error_message() ) . '</p></div>'; }
				elseif ( isset( $result['records'] ) ) {
					echo '<h2>' . esc_html__( 'Preview: not saved', 'botcreds-agent-memory' ) . '</h2><p>' . esc_html( $result['provider'] . '/' . $result['model'] . ' · tokens: ' . wp_json_encode( $result['token_usage'] ) ) . '</p>';
					if ( ! $result['records'] ) { echo '<p>' . esc_html__( 'No durable suggestions found in this selection.', 'botcreds-agent-memory' ) . '</p>'; }
					foreach ( $result['records'] as $r ) { echo '<article class="card"><h3>' . esc_html( $r['statement'] ) . '</h3><p>' . esc_html( $r['rationale'] ) . '</p>'; foreach ( $r['evidence'] as $ref ) { echo '<blockquote>' . esc_html( $ref['quote'] ) . '</blockquote>'; } self::start_form( $scope, 'save', array( 'record' => Botcreds_Memory_Archive::encode( $r ) ) ); submit_button( __( 'Save suggestion for review', 'botcreds-agent-memory' ), 'secondary', 'submit', false ); echo '</form></article>'; }
					echo '<p>' . esc_html__( 'Unsaved previews disappear when you leave this page. Refresh does not repeat generation; a new explicit request may incur a new charge.', 'botcreds-agent-memory' ) . '</p>';
				} else { echo '<div class="notice notice-success"><p>' . esc_html__( 'Action completed. Current state is shown below.', 'botcreds-agent-memory' ) . '</p></div>'; }
			}
			$list = self::result( Botcreds_Memory_Proposals::listing( self::request( array( 'scope' => $scope, 'after' => $after ) ) ) );
			if ( is_wp_error( $list ) ) { echo '<p>' . esc_html( $list->get_error_message() ) . '</p>'; }
			else { echo '<h2>' . esc_html__( 'Suggestions inbox', 'botcreds-agent-memory' ) . '</h2>'; if ( ! $list['proposals'] ) { echo '<p>' . esc_html__( 'No suggestions on this page. Select archived messages below to generate a preview, or submit proposals through the API.', 'botcreds-agent-memory' ) . '</p>'; }
				foreach ( $list['proposals'] as $p ) { $detail = self::result( Botcreds_Memory_Proposals::retrieve( self::request( array( 'scope' => $scope, 'proposal_id' => $p['proposal_id'] ) ) ) ); if ( ! is_wp_error( $detail ) ) { self::detail( $scope, $detail ); } }
				if ( count( $list['proposals'] ) === 20 ) { echo '<p><a href="' . esc_url( add_query_arg( array( 'page' => 'botcreds-memory-suggestions', 'scope' => $scope, 'after' => $list['next_cursor'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Next suggestions', 'botcreds-agent-memory' ) . '</a></p>'; }
			}
			$archive_after = isset( $_GET['archive_after'] ) && is_string( $_GET['archive_after'] ) ? sanitize_text_field( wp_unslash( $_GET['archive_after'] ) ) : '0'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only cursor.
			if ( ! ctype_digit( $archive_after ) || strlen( $archive_after ) > 18 ) { $archive_after = '0'; }
			$events = self::result( Botcreds_Memory_Archive::events( self::request( array( 'scope' => $scope, 'after' => $archive_after ) ) ) );
			echo '<h2>' . esc_html__( 'Generate suggestions from original messages', 'botcreds-agent-memory' ) . '</h2>';
			if ( ! is_wp_error( $events ) && $events['events'] ) {
				self::start_form( $scope, 'generate', array( 'ticket' => wp_generate_uuid4() ) );
				foreach ( $events['events'] as $item ) { $e = $item['event']; $ref = array( 'source' => $e['source'], 'session_id' => $e['session_id'], 'event_id' => $e['event_id'], 'sequence' => $e['sequence'], 'content_hash' => $item['content_hash'] ); echo '<p><label><input type="checkbox" name="selected[]" value="' . esc_attr( Botcreds_Memory_Archive::encode( $ref ) ) . '"> ' . esc_html( $e['occurred_at'] . ' · ' . $e['source'] . ' / ' . $e['session_id'] . ' · ' . $e['type'] ) . '</label></p><pre style="white-space:pre-wrap">' . esc_html( $e['content'] ) . '</pre>'; }
				echo '<p><label>' . esc_html__( 'Configured provider ID', 'botcreds-agent-memory' ) . ' <input name="provider" value="openai" required></label> <label>' . esc_html__( 'Exact model ID', 'botcreds-agent-memory' ) . ' <input name="model" required></label></p><p><label><input type="checkbox" name="generation_authorized" value="yes" required> ' . esc_html__( 'I reviewed these selected messages and authorize their export to the configured provider and a potentially billable generation. Provider retention settings apply.', 'botcreds-agent-memory' ) . '</label></p>';
				submit_button( __( 'Generate preview', 'botcreds-agent-memory' ), 'primary', 'submit', false ); echo '</form>';
				if ( count( $events['events'] ) === 20 ) { echo '<p><a href="' . esc_url( add_query_arg( array( 'page' => 'botcreds-memory-suggestions', 'scope' => $scope, 'archive_after' => $events['next_cursor'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Next archived messages', 'botcreds-agent-memory' ) . '</a></p>'; }
			} else { echo '<p>' . esc_html__( 'No archived originals on this page. Curated memory entries are not transcripts. Automatic capture is not included in this release.', 'botcreds-agent-memory' ) . '</p>'; }
		} catch ( Throwable $error ) { echo '<div class="notice notice-error"><p>' . esc_html__( 'Suggestions are temporarily unavailable. No successful action is implied. Do not automatically retry generation after an uncertain outcome.', 'botcreds-agent-memory' ) . '</p></div>'; }
		echo '</div>';
	}
}
