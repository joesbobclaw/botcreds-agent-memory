<?php
/** Scope-bound session index. Mutable client assertions, never curated facts or capture attestations. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Botcreds_Memory_Sessions {
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory_sessions';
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
			revision bigint unsigned NOT NULL,
			payload_hash char(64) NOT NULL,
			payload longtext NOT NULL,
			updated_by bigint unsigned NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_hash (identity_hash)
		) ENGINE=InnoDB {$charset};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( 'botcreds_memory_session_schema', '1', false );
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/sessions', array(
			'methods' => 'POST', 'callback' => array( __CLASS__, 'save' ),
			'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ),
		) );
		register_rest_route( 'botcreds-memory/v1', '/sessions/(?P<session_id>[A-Za-z0-9_.:-]+)', array(
			'methods' => 'GET', 'callback' => array( __CLASS__, 'retrieve' ),
			'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ),
		) );
	}

	private static function identifier( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $value );
	}

	public static function normalize( $record ) {
		$keys = array( 'source', 'session_id', 'title', 'status', 'summary' );
		if ( ! is_array( $record ) || array_diff( array_keys( $record ), array_merge( $keys, array( 'summary_checkpoint_id' ) ) ) || array_diff( $keys, array_keys( $record ) )
			|| ! self::identifier( $record['source'] ) || ! self::identifier( $record['session_id'] )
			|| ! in_array( $record['status'], array( 'active', 'idle', 'completed', 'interrupted', 'unknown' ), true ) ) { return null; }
		foreach ( array( 'title' => 200, 'summary' => 8192 ) as $field => $limit ) {
			if ( ! is_string( $record[ $field ] ) || strlen( $record[ $field ] ) > $limit || ! preg_match( '//u', $record[ $field ] ) ) { return null; }
		}
		if ( array_key_exists( 'summary_checkpoint_id', $record ) && ! self::identifier( $record['summary_checkpoint_id'] ) ) { return null; }
		if ( array_key_exists( 'summary_checkpoint_id', $record ) ) { $keys[] = 'summary_checkpoint_id'; }
		$normalized = array();
		foreach ( $keys as $key ) { $normalized[ $key ] = $record[ $key ]; }
		return $normalized;
	}

	private static function identity( string $scope, string $source, string $session_id ): string {
		return hash( 'sha256', implode( "\0", array( $scope, $source, $session_id ) ) );
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function lookup( string $scope, string $identity ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", $identity, $scope ), ARRAY_A );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	private static function response( string $scope, array $row ) {
		$record = json_decode( $row['payload'], true );
		if ( self::normalize( $record ) === null || ! hash_equals( $row['payload_hash'], hash( 'sha256', $row['payload'] ) ) ) {
			return new WP_Error( 'session_unverified', 'Session bytes could not be verified.', array( 'status' => 503 ) );
		}
		return new WP_REST_Response( array( 'scope' => $scope, 'record' => $record, 'revision' => (int) $row['revision'],
			'payload_hash' => $row['payload_hash'], 'updated_by' => (int) $row['updated_by'], 'updated_at' => $row['updated_at'],
			'trust' => 'untrusted_client_metadata', 'capture_status' => 'not_assessed' ), 200 );
	}

	/** Database compare-and-swap, not a read-then-unconditional-write. */
	public static function save( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::save_scoped( $request ); } );
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function save_scoped( WP_REST_Request $request ) {
		global $wpdb;
		$scope = $request->get_param( 'scope' );
		if ( ! Botcreds_Memory_Archive::authorized( $scope ) ) { return Botcreds_Memory_Archive::permission( $request ); }
		$record = self::normalize( $request->get_param( 'record' ) );
		$expected = $request->get_param( 'expected_revision' );
		if ( null === $record || ! is_int( $expected ) || $expected < 0 || $expected >= 2147483647 ) {
			return new WP_Error( 'session_invalid', 'Use bounded session metadata and an integer expected_revision (0 to create).', array( 'status' => 400 ) );
		}
		$guard = Botcreds_Memory_Sync::session_guard( $scope, $record['source'], $record['session_id'] );
		if ( is_wp_error( $guard ) ) { return $guard; }
		if ( isset( $record['summary_checkpoint_id'] ) ) {
			$association = Botcreds_Memory_Checkpoints::associate( $scope, $record['source'], $record['session_id'], $record['summary_checkpoint_id'] );
			if ( is_wp_error( $association ) ) { return $association; }
		}
		$identity = self::identity( $scope, $record['source'], $record['session_id'] );
		$payload = Botcreds_Memory_Archive::encode( $record );
		$hash = hash( 'sha256', $payload );
		$table = self::table();
		if ( 0 === $expected ) {
			$written = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` (identity_hash,scope,revision,payload_hash,payload,updated_by,updated_at)
				VALUES (%s,%s,1,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
				$identity, $scope, $hash, $payload, get_current_user_id(), current_time( 'mysql', true ) ) );
		} else {
			$written = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET revision=revision+1,payload_hash=%s,payload=%s,updated_by=%d,updated_at=%s
				WHERE identity_hash=%s AND BINARY scope=BINARY %s AND revision=%d",
				$hash, $payload, get_current_user_id(), current_time( 'mysql', true ), $identity, $scope, $expected ) );
		}
		if ( false === $written ) { return new WP_Error( 'session_storage_failed', 'Session storage unavailable; retry the same revision and payload.', array( 'status' => 503 ) ); }
		if ( 1 === $written ) { Botcreds_Memory_Sync::changed( $scope, 'session', $identity ); }
		$row = self::lookup( $scope, $identity );
		// Matching state at exactly expected+1 permits a lost-ack replay. Read-back older than the target revision cannot produce a success.
		if ( ! $row || (int) $row['revision'] < $expected + 1 ) {
			return new WP_Error( 'session_unverified', 'Session update not yet verified; retry the same revision and payload.', array( 'status' => 503 ) );
		}
		if ( (int) $row['revision'] !== $expected + 1 || $row['payload'] !== $payload || ! hash_equals( $row['payload_hash'], $hash ) ) {
			return new WP_Error( 'session_conflict', 'Revision conflict; retrieve the current session before merging deliberately.', array( 'status' => 409 ) );
		}
		return self::response( $scope, $row );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	public static function retrieve( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::retrieve_scoped( $request ); } );
	}

	private static function retrieve_scoped( WP_REST_Request $request ) {
		global $wpdb;
		$scope = $request->get_param( 'scope' );
		if ( ! Botcreds_Memory_Archive::authorized( $scope ) ) { return Botcreds_Memory_Archive::permission( $request ); }
		$source = $request->get_param( 'source' ); $session_id = $request->get_param( 'session_id' );
		if ( ! self::identifier( $source ) || ! self::identifier( $session_id ) ) {
			return new WP_Error( 'session_invalid', 'Valid source and session_id are required.', array( 'status' => 400 ) );
		}
		$guard = Botcreds_Memory_Sync::session_guard( $scope, $source, $session_id );
		if ( is_wp_error( $guard ) ) { return $guard; }
		$row = self::lookup( $scope, self::identity( $scope, $source, $session_id ) );
		if ( ! empty( $wpdb->last_error ) ) { return new WP_Error( 'session_storage_failed', 'Session storage unavailable.', array( 'status' => 503 ) ); }
		if ( ! $row ) { return new WP_Error( 'session_not_found', 'Session not found.', array( 'status' => 404 ) ); }
		return self::response( $scope, $row );
	}
}
