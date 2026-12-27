<?php
/** Evidence-backed proposals and append-only reviews. Never writes curated KV memory or executes Skills. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Botcreds_Memory_Proposals {
	public static function table(): string { global $wpdb; return $wpdb->prefix . 'botcreds_memory_proposals'; }
	public static function identity( string $scope, string $id ): string { return hash( 'sha256', $scope . "\0proposal\0" . $id ); }
	public static function identifier( $value ): bool { return is_string( $value ) && (bool) preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $value ); }
	private static function text( $value, int $max, bool $empty = false ): bool {
		return is_string( $value ) && ( $empty || strlen( trim( $value ) ) > 0 ) && strlen( $value ) <= $max && (bool) preg_match( '//u', $value );
	}
	// Fixed plugin-owned schema identifiers; no post API represents this immutable scoped ledger.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	public static function install(): void {
		global $wpdb; $table = self::table(); $charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			identity_hash char(64) NOT NULL,
			scope varchar(128) NOT NULL,
			record_type varchar(8) NOT NULL,
			parent_hash char(64) NOT NULL,
			revision bigint unsigned NOT NULL DEFAULT 0,
			topic_hash char(64) NOT NULL,
			payload_hash char(64) NOT NULL,
			payload longtext NOT NULL,
			uploader_id bigint unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_hash (identity_hash),
			UNIQUE KEY parent_revision (parent_hash,record_type,revision),
			KEY scope_cursor (scope,record_type,id),
			KEY topic (scope,topic_hash)
		) ENGINE=InnoDB {$charset};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) { update_option( 'botcreds_memory_proposal_schema', '1', false ); }
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	public static function normalize( $record ) {
		$keys = array( 'proposal_id', 'kind', 'topic', 'statement', 'rationale', 'producer', 'evidence', 'links', 'files' );
		if ( ! is_array( $record ) || array_diff( array_keys( $record ), $keys ) || array_diff( $keys, array_keys( $record ) )
			|| ! self::identifier( $record['proposal_id'] ) || ! in_array( $record['kind'], array( 'fact', 'decision', 'skill' ), true )
			|| ! Botcreds_Memory_Archive::valid_scope( $record['topic'] ) || ! self::text( $record['statement'], 4096 ) || ! self::text( $record['rationale'], 2048 )
			|| ! is_array( $record['producer'] ) || count( $record['producer'] ) !== 2 || ! self::identifier( $record['producer']['name'] ?? null ) || ! self::identifier( $record['producer']['version'] ?? null ) ) { return null; }
		foreach ( array( 'evidence' => 10, 'links' => 8, 'files' => 8 ) as $key => $max ) {
			if ( ! is_array( $record[ $key ] ) || array_values( $record[ $key ] ) !== $record[ $key ] || count( $record[ $key ] ) > $max ) { return null; }
		}
		if ( ! $record['evidence'] || ( 'skill' === $record['kind'] ) !== (bool) $record['files'] ) { return null; }
		$refs = array(); $links = array(); $files = array(); $total = 0;
		foreach ( $record['evidence'] as $ref ) {
			if ( ! is_array( $ref ) || count( $ref ) !== 6 || ! self::identifier( $ref['source'] ?? null ) || ! self::identifier( $ref['session_id'] ?? null ) || ! self::identifier( $ref['event_id'] ?? null )
				|| ! is_int( $ref['sequence'] ?? null ) || $ref['sequence'] < 0 || $ref['sequence'] > 2147483647 || ! is_string( $ref['content_hash'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $ref['content_hash'] ) || ! self::text( $ref['quote'] ?? null, 1024 ) ) { return null; }
			$key = implode( "\0", array( $ref['source'], $ref['session_id'], $ref['event_id'] ) ); if ( isset( $refs[ $key ] ) ) { return null; }
			$refs[ $key ] = array( 'source' => $ref['source'], 'session_id' => $ref['session_id'], 'event_id' => $ref['event_id'], 'sequence' => $ref['sequence'], 'content_hash' => $ref['content_hash'], 'quote' => $ref['quote'] );
		}
		foreach ( $record['links'] as $link ) {
			if ( ! is_array( $link ) || count( $link ) !== 2 || ! self::identifier( $link['proposal_id'] ?? null ) || $link['proposal_id'] === $record['proposal_id'] || ! in_array( $link['type'] ?? null, array( 'supports', 'contradicts', 'supersedes' ), true ) ) { return null; }
			$key = $link['proposal_id']; if ( isset( $links[ $key ] ) ) { return null; }
			$links[ $key ] = array( 'proposal_id' => $key, 'type' => $link['type'] );
		}
		foreach ( $record['files'] as $file ) {
			if ( ! is_array( $file ) || count( $file ) !== 2 || ! is_string( $file['path'] ?? null ) || strlen( $file['path'] ) > 128
				|| ! preg_match( '#\A[A-Za-z0-9][A-Za-z0-9_.-]*(/[A-Za-z0-9][A-Za-z0-9_.-]*)*\z#', $file['path'] ) || ! self::text( $file['text'] ?? null, 8192 ) || isset( $files[ $file['path'] ] ) ) { return null; }
			$total += strlen( $file['text'] ); $files[ $file['path'] ] = array( 'path' => $file['path'], 'text' => $file['text'] );
		}
		if ( $total > 32768 || ( 'skill' === $record['kind'] && ! isset( $files['SKILL.md'] ) ) ) { return null; }
		ksort( $refs ); ksort( $links ); ksort( $files );
		$record['producer'] = array( 'name' => $record['producer']['name'], 'version' => $record['producer']['version'] );
		$record['evidence'] = array_values( $refs ); $record['links'] = array_values( $links ); $record['files'] = array_values( $files );
		$normalized = array(); foreach ( $keys as $key ) { $normalized[ $key ] = $record[ $key ]; } return $normalized;
	}
	public static function register_routes(): void {
		foreach ( array( '/proposals' => array( array( 'GET', 'listing' ), array( 'POST', 'create' ) ), '/proposals/(?P<proposal_id>[A-Za-z0-9_.:-]+)' => array( array( 'GET', 'retrieve' ) ),
			'/proposals/(?P<proposal_id>[A-Za-z0-9_.:-]+)/revisions' => array( array( 'POST', 'revise' ) ),
			'/proposals/(?P<proposal_id>[A-Za-z0-9_.:-]+)/reviews' => array( array( 'GET', 'history' ), array( 'POST', 'review' ) ) ) as $path => $handlers ) {
			$routes = array(); foreach ( $handlers as $handler ) { $routes[] = array( 'methods' => $handler[0], 'callback' => array( __CLASS__, $handler[1] ), 'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ) ); }
			register_rest_route( 'botcreds-memory/v1', $path, $routes );
		}
	}
	private static function error( string $code, string $message, int $status = 409 ) { return new WP_Error( $code, $message, array( 'status' => $status ) ); }
	private static function decoded( array $row ) {
		$record = json_decode( $row['payload'], true );
		if ( ! hash_equals( $row['payload_hash'], hash( 'sha256', $row['payload'] ) ) ) { throw new RuntimeException( 'proposal ledger bytes unverified' ); }
		if ( 'proposal' === $row['record_type'] ) {
			if ( null === self::normalize( $record ) || ! hash_equals( $row['identity_hash'], self::identity( $row['scope'], $record['proposal_id'] ) ) || $row['parent_hash'] !== $row['identity_hash'] || (int) $row['revision'] !== 0 || $row['topic_hash'] !== hash( 'sha256', $row['scope'] . "\0" . $record['topic'] ) ) { throw new RuntimeException( 'proposal identity unverified' ); }
		} elseif ( 'review' !== $row['record_type'] || (int) $row['revision'] < 1 || ! hash_equals( $row['identity_hash'], hash( 'sha256', $row['parent_hash'] . "\0review\0" . (int) $row['revision'] ) ) || ! is_array( $record ) || count( $record ) !== 2 || ! in_array( $record['status'] ?? null, array( 'accepted', 'rejected' ), true ) || ! self::text( $record['note'] ?? null, 2048, true ) ) { throw new RuntimeException( 'review bytes unverified' ); }
		return $record;
	}
	// Fixed plugin identifiers and prepared values. Uncached scope-locked ledger reads/writes are required for review/deletion consistency.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function lookup( string $scope, string $identity ) {
		global $wpdb; $table = self::table(); $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", $identity, $scope ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'proposal lookup unavailable' ); } return $row;
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function require_proposal( string $scope, $id ) {
		if ( ! self::identifier( $id ) ) { return self::error( 'proposal_invalid', 'Valid proposal_id required.', 400 ); }
		$identity = self::identity( $scope, $id );
		if ( Botcreds_Memory_Sync::deleted( $scope, 'proposal', $identity ) ) { return self::error( 'proposal_deleted', 'Proposal identity was permanently deleted.', 410 ); }
		$row = self::lookup( $scope, $identity ); if ( ! $row ) { return self::error( 'proposal_not_found', 'Proposal not found.', 404 ); }
		if ( 'proposal' !== $row['record_type'] ) { throw new RuntimeException( 'invalid proposal row' ); } self::decoded( $row ); return $row;
	}
	// Fixed plugin identifiers, prepared values and scope-locked uncached evidence lookup; never follows external links.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function evidence( string $scope, array $record ) {
		global $wpdb; $table = Botcreds_Memory_Archive::table(); $partial = false;
		foreach ( $record['evidence'] as $ref ) {
			$guard = Botcreds_Memory_Sync::session_guard( $scope, $ref['source'], $ref['session_id'] ); if ( is_wp_error( $guard ) ) { return $guard; }
			$identity = hash( 'sha256', implode( "\0", array( $scope, $ref['source'], $ref['session_id'], $ref['event_id'] ) ) );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", $identity, $scope ), ARRAY_A );
			if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'proposal evidence lookup failed' ); }
			$event = $row ? json_decode( $row['payload'], true ) : null;
			if ( ! $row || null === Botcreds_Memory_Archive::normalize( $event ) || ! hash_equals( $ref['content_hash'], $row['content_hash'] ) || ! hash_equals( $ref['content_hash'], hash( 'sha256', $row['payload'] ) )
				|| $event['source'] !== $ref['source'] || $event['session_id'] !== $ref['session_id'] || $event['event_id'] !== $ref['event_id'] || $event['sequence'] !== $ref['sequence'] || false === strpos( $event['content'], $ref['quote'] ) ) {
				return self::error( 'proposal_evidence_unverified', 'Every quote must match hash-verified original evidence in this scope.' );
			}
			$partial = $partial || $event['redacted'] || $event['truncated'];
		}
		return array( 'quotes' => 'verified_verbatim', 'capture' => $partial ? 'partial' : 'selected_originals_only', 'semantic_entailment' => 'not_verified' );
	}
	// Fixed plugin ledger identifiers and prepared values; latest review is read inside the same scope lock as append.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function latest( string $scope, string $identity ) {
		global $wpdb; $table = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND parent_hash=%s AND record_type='review' ORDER BY revision DESC LIMIT 1", $scope, $identity ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'review lookup failed' ); } if ( $row ) { self::decoded( $row ); } return $row;
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// Fixed plugin ledger identifiers and prepared values; inserts are immutable and receipt-verified under the scope transaction.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function append( string $scope, string $identity, string $type, string $parent, int $revision, string $topic_hash, array $record ) {
		global $wpdb; $table = self::table(); $payload = Botcreds_Memory_Archive::encode( $record ); $hash = hash( 'sha256', $payload );
		$result = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` (identity_hash,scope,record_type,parent_hash,revision,topic_hash,payload_hash,payload,uploader_id,created_at) VALUES (%s,%s,%s,%s,%d,%s,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
			$identity, $scope, $type, $parent, $revision, $topic_hash, $hash, $payload, get_current_user_id(), current_time( 'mysql', true ) ) );
		if ( false === $result ) { return self::error( 'proposal_storage_failed', 'Proposal ledger unavailable; retry identical operation.', 503 ); }
		$row = self::lookup( $scope, $identity ); if ( ! $row ) { return self::error( 'proposal_unverified', 'Ledger write not yet verified; retry identical operation.', 503 ); }
		if ( $row['payload'] !== $payload || ! hash_equals( $row['payload_hash'], $hash ) ) { return self::error( 'proposal_conflict', 'Immutable identity already has different content.' ); }
		if ( 1 === $result ) { Botcreds_Memory_Sync::changed( $scope, 'proposal', $parent ); } return $row;
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function receipt( string $scope, array $row, array $verification, bool $alternatives = true ) {
		$record = self::decoded( $row ); $latest = self::latest( $scope, $row['identity_hash'] );
		return new WP_REST_Response( array( 'scope' => $scope, 'record' => $record, 'payload_hash' => $row['payload_hash'], 'identity_hash' => $row['identity_hash'], 'uploader_id' => (int) $row['uploader_id'], 'created_at' => $row['created_at'],
			'status' => $latest ? self::decoded( $latest )['status'] : 'pending', 'review_revision' => $latest ? (int) $latest['revision'] : 0,
			'last_review' => $latest ? array( 'record' => self::decoded( $latest ), 'reviewed_by' => (int) $latest['uploader_id'], 'created_at' => $latest['created_at'] ) : null,
			'source_verification' => $verification, 'alternatives' => $alternatives ? self::alternatives( $scope, $row, $record ) : array(),
			'trust' => 'proposal_not_canonical_memory', 'canonical_memory_written' => false, 'skill_installed' => false ), 200 );
	}
	// Same-scope topic lookup only. Different text is a review signal, not proof of contradiction.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function alternatives( string $scope, array $row, array $record ): array {
		global $wpdb; $table = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND record_type='proposal' AND topic_hash=%s AND identity_hash<>%s ORDER BY id ASC LIMIT 21", $scope, $row['topic_hash'], $row['identity_hash'] ), ARRAY_A );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'alternative lookup failed' ); }
		$items = array(); foreach ( array_slice( $rows, 0, 20 ) as $other ) { $candidate = self::decoded( $other );
			$items[] = array( 'proposal_id' => $candidate['proposal_id'], 'statement' => $candidate['statement'], 'kind' => $candidate['kind'], 'relation' => $candidate['kind'] === $record['kind'] && $candidate['statement'] === $record['statement'] && $candidate['files'] === $record['files'] ? 'exact_content_duplicate' : 'different_content_requires_review' ); }
		return array( 'items' => $items, 'more_possible' => count( $rows ) > 20, 'automatic_resolution' => false );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function create( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			$scope = $request->get_param( 'scope' ); $record = self::normalize( $request->get_param( 'record' ) );
			if ( null === $record ) { return self::error( 'proposal_invalid', 'Use a bounded typed proposal with verbatim evidence and safe relative Skill files.', 400 ); }
			$identity = self::identity( $scope, $record['proposal_id'] );
			if ( Botcreds_Memory_Sync::deleted( $scope, 'proposal', $identity ) ) { return self::error( 'proposal_deleted', 'Proposal identity was permanently deleted.', 410 ); }
			$verification = self::evidence( $scope, $record ); if ( is_wp_error( $verification ) ) { return $verification; }
			foreach ( $record['links'] as $link ) {
				$target = self::require_proposal( $scope, $link['proposal_id'] ); if ( is_wp_error( $target ) ) { return $target; }
				// Carry linked evidence forward so deletion remains complete without an unbounded graph traversal.
				foreach ( self::decoded( $target )['evidence'] as $needed ) {
					$found = false; foreach ( $record['evidence'] as $ref ) { if ( $ref['source'] === $needed['source'] && $ref['session_id'] === $needed['session_id'] && $ref['event_id'] === $needed['event_id'] && $ref['sequence'] === $needed['sequence'] && $ref['content_hash'] === $needed['content_hash'] ) { $found = true; break; } }
					if ( ! $found ) { return self::error( 'proposal_link_evidence_required', 'Linked proposals require their source evidence to remain in this proposal too.' ); }
				}
			}
			$row = self::append( $scope, $identity, 'proposal', $identity, 0, hash( 'sha256', $scope . "\0" . $record['topic'] ), $record );
			return is_wp_error( $row ) ? $row : self::receipt( $scope, $row, $verification );
		} );
	}
	public static function retrieve( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			$scope = $request->get_param( 'scope' ); $row = self::require_proposal( $scope, $request->get_param( 'proposal_id' ) ); if ( is_wp_error( $row ) ) { return $row; }
			$verification = self::evidence( $scope, self::decoded( $row ) ); return is_wp_error( $verification ) ? $verification : self::receipt( $scope, $row, $verification );
		} );
	}
	/** Revisions are new pending proposals with unchanged source evidence and explicit ancestry. */
	public static function revise( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			$detail = self::retrieve( $request ); if ( is_wp_error( $detail ) ) { return $detail; } $detail = $detail->get_data();
			if ( $request->get_param( 'expected_payload_hash' ) !== $detail['payload_hash'] ) { return self::error( 'proposal_revision_conflict', 'Retrieve the exact original before revising.' ); }
			$record = $detail['record']; $record['links'] = array( array( 'proposal_id' => $record['proposal_id'], 'type' => 'supersedes' ) );
			$revision_id = $request->get_param( 'revision_id' );
			if ( ! self::identifier( $revision_id ) || $revision_id === $record['proposal_id'] ) { return self::error( 'proposal_revision_invalid', 'Supply a new stable revision_id; retry it unchanged after a lost acknowledgment.', 400 ); }
			$record['proposal_id'] = $revision_id; $record['statement'] = $request->get_param( 'statement' ); $record['rationale'] = $request->get_param( 'rationale' );
			$record['producer'] = array( 'name' => 'reviewer:' . get_current_user_id(), 'version' => BOTCREDS_MEMORY_VERSION );
			$create = new WP_REST_Request(); $create->set_param( 'scope', $request->get_param( 'scope' ) ); $create->set_param( 'record', $record );
			return self::create( $create );
		} );
	}
	public static function review( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			$scope = $request->get_param( 'scope' ); $row = self::require_proposal( $scope, $request->get_param( 'proposal_id' ) ); if ( is_wp_error( $row ) ) { return $row; }
			$verification = self::evidence( $scope, self::decoded( $row ) ); if ( is_wp_error( $verification ) ) { return $verification; }
			$expected = $request->get_param( 'expected_revision' ); $status = $request->get_param( 'status' ); $note = $request->get_param( 'note' );
			if ( ! is_int( $expected ) || $expected < 0 || $expected >= 2147483647 || ! in_array( $status, array( 'accepted', 'rejected' ), true ) || ! self::text( $note, 2048, true ) ) { return self::error( 'proposal_review_invalid', 'Use accepted/rejected, a bounded note and integer expected_revision.', 400 ); }
			$record = array( 'status' => $status, 'note' => $note ); $latest = self::latest( $scope, $row['identity_hash'] ); $current = $latest ? (int) $latest['revision'] : 0;
			if ( $current === $expected + 1 && self::decoded( $latest ) === $record && (int) $latest['uploader_id'] === get_current_user_id() ) { return self::receipt( $scope, $row, $verification ); }
			if ( class_exists( 'Botcreds_Memory_Applications', false ) && Botcreds_Memory_Applications::receipt( $scope, $request->get_param( 'proposal_id' ) ) ) { return self::error( 'proposal_already_applied', 'Applied proposals cannot be re-reviewed. Create and review a revision instead.' ); }
			if ( $current !== $expected ) { return self::error( 'proposal_review_conflict', 'Review changed; retrieve current state before deciding deliberately.' ); }
			$identity = hash( 'sha256', $row['identity_hash'] . "\0review\0" . ( $current + 1 ) );
			$written = self::append( $scope, $identity, 'review', $row['identity_hash'], $current + 1, '', $record ); if ( is_wp_error( $written ) ) { return $written; }
			$confirmed = self::latest( $scope, $row['identity_hash'] );
			if ( ! $confirmed || (int) $confirmed['revision'] !== $current + 1 || $confirmed['identity_hash'] !== $identity ) { return self::error( 'proposal_review_unverified', 'Review acknowledgment unavailable; retry identical operation.', 503 ); }
			return self::receipt( $scope, $row, $verification );
		} );
	}
	// Scope-filtered bounded listing/history. No prose from another scope and no blind canonical-memory application.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function listing( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			global $wpdb; $scope = $request->get_param( 'scope' ); $after = $request->get_param( 'after' ) ?? '0'; $topic = $request->get_param( 'topic' );
			if ( ! is_scalar( $after ) || ! ctype_digit( (string) $after ) || strlen( (string) $after ) > 18 || ( null !== $topic && ! Botcreds_Memory_Archive::valid_scope( $topic ) ) ) { return self::error( 'proposal_cursor_invalid', 'Invalid cursor or topic.', 400 ); }
			$table = self::table(); $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND record_type='proposal' AND id>%d AND (%d=0 OR topic_hash=%s) ORDER BY id ASC LIMIT 20", $scope, (int) $after, null === $topic ? 0 : 1, hash( 'sha256', $scope . "\0" . ( $topic ?? '' ) ) ), ARRAY_A );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'proposal listing unavailable' ); }
			$items = array(); foreach ( $rows as $row ) { $record = self::decoded( $row ); $review = self::latest( $scope, $row['identity_hash'] );
				$items[] = array( 'proposal_id' => $record['proposal_id'], 'kind' => $record['kind'], 'topic' => $record['topic'], 'payload_hash' => $row['payload_hash'], 'status' => $review ? self::decoded( $review )['status'] : 'pending', 'review_revision' => $review ? (int) $review['revision'] : 0 ); $after = (string) $row['id']; }
			return new WP_REST_Response( array( 'scope' => $scope, 'proposals' => $items, 'next_cursor' => (string) $after, 'trust' => 'proposal_index_not_canonical_memory' ), 200 );
		} );
	}
	public static function history( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			global $wpdb; $scope = $request->get_param( 'scope' ); $row = self::require_proposal( $scope, $request->get_param( 'proposal_id' ) ); if ( is_wp_error( $row ) ) { return $row; }
			$after = $request->get_param( 'after' ) ?? '0'; if ( ! is_scalar( $after ) || ! ctype_digit( (string) $after ) || strlen( (string) $after ) > 10 ) { return self::error( 'proposal_cursor_invalid', 'Invalid review cursor.', 400 ); }
			$table = self::table(); $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND parent_hash=%s AND record_type='review' AND revision>%d ORDER BY revision ASC LIMIT 20", $scope, $row['identity_hash'], (int) $after ), ARRAY_A );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'review history unavailable' ); }
			$items = array(); foreach ( $rows as $review ) { $items[] = array( 'revision' => (int) $review['revision'], 'record' => self::decoded( $review ), 'reviewed_by' => (int) $review['uploader_id'], 'created_at' => $review['created_at'] ); $after = (string) $review['revision']; }
			return new WP_REST_Response( array( 'scope' => $scope, 'proposal_id' => $request->get_param( 'proposal_id' ), 'reviews' => $items, 'next_cursor' => (string) $after ), 200 );
		} );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// Purge entire dependent proposals/reviews; no rewriting multi-source evidence. Same transaction as source deletion.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function purge_session( string $scope, string $source, string $session ): void {
		global $wpdb; $table = self::table(); $after = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND record_type='proposal' AND id>%d ORDER BY id ASC LIMIT 100", $scope, $after ), ARRAY_A );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'proposal purge lookup failed' ); }
			foreach ( $rows as $row ) { $after = (int) $row['id']; $record = self::decoded( $row );
				foreach ( $record['evidence'] as $ref ) { if ( $ref['source'] === $source && $ref['session_id'] === $session ) {
					if ( class_exists( 'Botcreds_Memory_Applications', false ) ) { Botcreds_Memory_Applications::purge( $scope, $record['proposal_id'] ); }
					if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE BINARY scope=BINARY %s AND parent_hash=%s", $scope, $row['identity_hash'] ) ) ) { throw new RuntimeException( 'proposal purge failed' ); }
					Botcreds_Memory_Sync::changed( $scope, 'proposal', $row['identity_hash'], 'deleted' ); break;
				} }
			}
		} while ( count( $rows ) === 100 );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
