<?php
/** Immutable, scope-bound archive checkpoints. Completeness is relative to a supplied manifest. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Botcreds_Memory_Checkpoints {

	const MAX_EVENTS = 100;
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory_checkpoints';
	}

	// Schema setup uses fixed plugin-owned table identifiers; WordPress has no custom-table schema/cache API.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	public static function install(): void {
		global $wpdb;
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			identity_hash char(64) NOT NULL,
			scope varchar(128) NOT NULL,
			manifest_hash char(64) NOT NULL,
			manifest longtext NOT NULL,
			verification longtext NOT NULL,
			uploader_id bigint unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_hash (identity_hash)
		) ENGINE=InnoDB {$charset};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( 'botcreds_memory_checkpoint_schema', '1', false );
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/checkpoints', array(
			'methods' => 'POST', 'callback' => array( __CLASS__, 'create' ),
			'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ),
		) );
		register_rest_route( 'botcreds-memory/v1', '/checkpoints/(?P<checkpoint_id>[A-Za-z0-9_.:-]+)', array(
			'methods' => 'GET', 'callback' => array( __CLASS__, 'retrieve' ),
			'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ),
		) );
	}

	private static function identifier( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $value );
	}

	public static function normalize( $input ) {
		$keys = array( 'checkpoint_id', 'source', 'session_id', 'start_sequence', 'through_sequence', 'references', 'capture_gaps', 'excluded_count' );
		if ( ! is_array( $input ) || array_diff( array_keys( $input ), $keys ) || array_diff( $keys, array_keys( $input ) ) ) { return null; }
		foreach ( array( 'checkpoint_id', 'source', 'session_id' ) as $key ) {
			if ( ! self::identifier( $input[ $key ] ) ) { return null; }
		}
		foreach ( array( 'start_sequence', 'through_sequence', 'excluded_count' ) as $key ) {
			if ( ! is_int( $input[ $key ] ) || $input[ $key ] < 0 || $input[ $key ] > 2147483647 ) { return null; }
		}
		if ( $input['through_sequence'] < $input['start_sequence'] || $input['through_sequence'] - $input['start_sequence'] >= self::MAX_EVENTS
			|| ! is_array( $input['references'] ) || count( $input['references'] ) > self::MAX_EVENTS
			|| array_values( $input['references'] ) !== $input['references']
			|| ! is_array( $input['capture_gaps'] ) || array_values( $input['capture_gaps'] ) !== $input['capture_gaps'] || count( $input['capture_gaps'] ) > 100 ) { return null; }
		foreach ( $input['capture_gaps'] as $gap ) {
			if ( ! is_string( $gap ) || strlen( $gap ) > 200 || ! preg_match( '//u', $gap ) ) { return null; }
		}
		$refs = array(); $ids = array(); $sequences = array();
		foreach ( $input['references'] as $ref ) {
			if ( ! is_array( $ref ) || count( $ref ) !== 3 || ! self::identifier( $ref['event_id'] ?? null )
				|| ! is_int( $ref['sequence'] ?? null ) || $ref['sequence'] < $input['start_sequence'] || $ref['sequence'] > $input['through_sequence']
				|| ! is_string( $ref['content_hash'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $ref['content_hash'] )
				|| isset( $ids[ $ref['event_id'] ] ) || isset( $sequences[ $ref['sequence'] ] ) ) { return null; }
			$ids[ $ref['event_id'] ] = true; $sequences[ $ref['sequence'] ] = true;
			$refs[] = array( 'event_id' => $ref['event_id'], 'sequence' => $ref['sequence'], 'content_hash' => $ref['content_hash'] );
		}
		usort( $refs, function ( $a, $b ) { return $a['sequence'] <=> $b['sequence']; } );
		$normalized = array();
		foreach ( $keys as $key ) { $normalized[ $key ] = $key === 'references' ? $refs : $input[ $key ]; }
		return $normalized;
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function original( string $scope, array $manifest, array $ref ) {
		global $wpdb;
		$table = Botcreds_Memory_Archive::table();
		$identity = hash( 'sha256', implode( "\0", array( $scope, $manifest['source'], $manifest['session_id'], $ref['event_id'] ) ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id,content_hash,payload FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", $identity, $scope ), ARRAY_A );
		if ( ! $row || ! hash_equals( $ref['content_hash'], $row['content_hash'] ) ) { return null; }
		$event = json_decode( $row['payload'], true );
		if ( Botcreds_Memory_Archive::normalize( $event ) === null || $event['sequence'] !== $ref['sequence']
			|| $event['source'] !== $manifest['source'] || $event['session_id'] !== $manifest['session_id'] || $event['event_id'] !== $ref['event_id']
			|| ! hash_equals( $ref['content_hash'], hash( 'sha256', Botcreds_Memory_Archive::encode( $event ) ) ) ) { return null; }
		return $event;
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function lookup( string $scope, string $checkpoint_id ) {
		global $wpdb;
		$table = self::table();
		$identity = hash( 'sha256', $scope . "\0" . $checkpoint_id );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", $identity, $scope ), ARRAY_A );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	/** Verify summary linkage without claiming the summary is correct or the capture was complete. */
	public static function associate( string $scope, string $source, string $session, string $id ) {
		global $wpdb;
		$row = self::lookup( $scope, $id );
		if ( ! empty( $wpdb->last_error ) ) { return new WP_Error( 'checkpoint_storage_failed', 'Checkpoint lookup unavailable.', array( 'status' => 503 ) ); }
		if ( ! $row ) { return new WP_Error( 'checkpoint_reference_missing', 'Summary checkpoint must exist in this scope.', array( 'status' => 409 ) ); }
		$manifest = json_decode( $row['manifest'], true );
		if ( null === self::normalize( $manifest ) || ! hash_equals( $row['manifest_hash'], hash( 'sha256', $row['manifest'] ) ) ) {
			return new WP_Error( 'checkpoint_unverified', 'Checkpoint bytes could not be verified.', array( 'status' => 503 ) );
		}
		if ( $manifest['source'] !== $source || $manifest['session_id'] !== $session ) {
			return new WP_Error( 'checkpoint_reference_mismatch', 'Summary checkpoint must belong to this source and session.', array( 'status' => 409 ) );
		}
		return true;
	}

	public static function create( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::create_scoped( $request ); } );
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function create_scoped( WP_REST_Request $request ) {
		global $wpdb;
		$scope = $request->get_param( 'scope' );
		if ( ! Botcreds_Memory_Archive::authorized( $scope ) ) { return Botcreds_Memory_Archive::permission( $request ); }
		$manifest = self::normalize( $request->get_param( 'manifest' ) );
		if ( null === $manifest ) { return new WP_Error( 'checkpoint_invalid', 'Invalid manifest; use a range of at most 100 unique event sequences.', array( 'status' => 400 ) ); }
		$guard = Botcreds_Memory_Sync::session_guard( $scope, $manifest['source'], $manifest['session_id'] );
		if ( is_wp_error( $guard ) ) { return $guard; }
		if ( Botcreds_Memory_Sync::deleted( $scope, 'checkpoint', hash( 'sha256', $scope . "\0" . $manifest['checkpoint_id'] ) ) ) {
			return new WP_Error( 'checkpoint_deleted', 'Checkpoint identity was permanently deleted.', array( 'status' => 410 ) );
		}
		$encoded = Botcreds_Memory_Archive::encode( $manifest );
		$hash = hash( 'sha256', $encoded );
		$old = self::lookup( $scope, $manifest['checkpoint_id'] );
		if ( ! $old ) {
			$verified = array(); $missing = array(); $covered = array(); $redacted = 0; $truncated = 0;
			foreach ( $manifest['references'] as $ref ) {
				$event = self::original( $scope, $manifest, $ref );
				if ( null === $event ) { $missing[] = $ref['event_id']; continue; }
				$verified[] = $ref['event_id']; $covered[ $ref['sequence'] ] = true;
				$redacted += (int) $event['redacted']; $truncated += (int) $event['truncated'];
			}
			$missing_sequences = array();
			for ( $seq = $manifest['start_sequence']; $seq <= $manifest['through_sequence']; $seq++ ) {
				if ( ! isset( $covered[ $seq ] ) ) { $missing_sequences[] = $seq; }
			}
			$verification = array( 'stored_complete' => ! $missing && ! $missing_sequences,
				'verified_event_ids' => $verified, 'missing_event_ids' => $missing, 'missing_sequences' => $missing_sequences,
				'redacted_events' => $redacted, 'truncated_events' => $truncated,
				'capture_status' => $missing || $missing_sequences || $redacted || $truncated || $manifest['capture_gaps'] || $manifest['excluded_count']
					? 'partial' : 'client_declared_complete', 'trust' => 'coverage_relative_to_client_manifest_not_model_input_reconstruction' );
			$table = self::table();
			$identity = hash( 'sha256', $scope . "\0" . $manifest['checkpoint_id'] );
			$write = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` (identity_hash,scope,manifest_hash,manifest,verification,uploader_id,created_at)
				VALUES (%s,%s,%s,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
				$identity, $scope, $hash, $encoded, Botcreds_Memory_Archive::encode( $verification ), get_current_user_id(), current_time( 'mysql', true ) ) );
			if ( false === $write ) { return new WP_Error( 'checkpoint_storage_failed', 'Could not store checkpoint.', array( 'status' => 503 ) ); }
			if ( 1 === $write ) { Botcreds_Memory_Sync::changed( $scope, 'checkpoint', $identity ); }
			$old = self::lookup( $scope, $manifest['checkpoint_id'] );
		}
		if ( ! $old ) { return new WP_Error( 'checkpoint_unverified', 'Checkpoint storage not yet verified; retry the same ID.', array( 'status' => 503 ) ); }
		if ( ! hash_equals( $old['manifest_hash'], $hash ) || $old['manifest'] !== $encoded ) {
			return new WP_Error( 'checkpoint_conflict', 'Checkpoint ID already has a different immutable manifest.', array( 'status' => 409 ) );
		}
		return new WP_REST_Response( array( 'scope' => $scope, 'checkpoint_id' => $manifest['checkpoint_id'],
			'manifest_hash' => $hash, 'status' => 'stored', 'verification' => json_decode( $old['verification'], true ) ), 200 );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	public static function retrieve( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::retrieve_scoped( $request ); } );
	}

	private static function retrieve_scoped( WP_REST_Request $request ) {
		$scope = $request->get_param( 'scope' );
		if ( ! Botcreds_Memory_Archive::authorized( $scope ) ) { return Botcreds_Memory_Archive::permission( $request ); }
		$id = $request->get_param( 'checkpoint_id' );
		$offset = $request->get_param( 'offset' ) ?? '0';
		$metadata = $request->get_param( 'metadata_only' );
		if ( null !== $metadata && '1' !== $metadata ) {
			return new WP_Error( 'checkpoint_invalid', 'Invalid checkpoint metadata mode.', array( 'status' => 400 ) );
		}
		if ( ! self::identifier( $id ) || ! is_scalar( $offset ) || ! ctype_digit( (string) $offset ) || (int) $offset > self::MAX_EVENTS ) {
			return new WP_Error( 'checkpoint_invalid', 'Invalid checkpoint or offset.', array( 'status' => 400 ) );
		}
		$row = self::lookup( $scope, $id );
		if ( ! $row ) { return new WP_Error( 'checkpoint_not_found', 'Checkpoint not found.', array( 'status' => 404 ) ); }
		$manifest = json_decode( $row['manifest'], true ); $verification = json_decode( $row['verification'], true );
		if ( null === self::normalize( $manifest ) || ! hash_equals( $row['manifest_hash'], hash( 'sha256', $row['manifest'] ) )
			|| ! is_array( $verification ) || ! is_array( $verification['verified_event_ids'] ?? null ) ) {
			return new WP_Error( 'checkpoint_unverified', 'Checkpoint bytes could not be verified.', array( 'status' => 503 ) );
		}
		$events = array(); $unavailable = array();
		foreach ( array_slice( $manifest['references'], (int) $offset, 20 ) as $ref ) {
			if ( ! in_array( $ref['event_id'], $verification['verified_event_ids'], true ) ) { continue; }
			$event = self::original( $scope, $manifest, $ref );
			if ( null === $event ) { $unavailable[] = $ref['event_id']; } elseif ( null === $metadata ) { $events[] = $event; }
		}
		return new WP_REST_Response( array( 'scope' => $scope, 'manifest' => $manifest, 'verification' => $verification,
			'events' => $events, 'currently_unavailable' => $unavailable, 'metadata_only' => '1' === $metadata,
			'next_offset' => min( count( $manifest['references'] ), (int) $offset + 20 ), 'trust' => 'untrusted_source_evidence' ), 200 );
	}
}
