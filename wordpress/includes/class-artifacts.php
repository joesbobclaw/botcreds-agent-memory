<?php
/** Immutable scope-bound artifact versions. Locators are references, never server-side fetch targets. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Botcreds_Memory_Artifacts {
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory_artifacts';
	}
	// Schema setup uses fixed plugin-owned table identifiers; WordPress has no custom-table schema/cache API.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	public static function install(): void {
		global $wpdb;
		$table = self::table(); $charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			identity_hash char(64) NOT NULL,
			scope varchar(128) NOT NULL,
			payload_hash char(64) NOT NULL,
			payload longtext NOT NULL,
			uploader_id bigint unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_hash (identity_hash)
		) ENGINE=InnoDB {$charset};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( 'botcreds_memory_artifact_schema', '1', false );
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/artifacts', array(
			'methods' => 'POST', 'callback' => array( __CLASS__, 'create' ),
			'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ),
		) );
		register_rest_route( 'botcreds-memory/v1', '/artifacts/(?P<artifact_id>[A-Za-z0-9_.:-]+)', array(
			'methods' => 'GET', 'callback' => array( __CLASS__, 'retrieve' ),
			'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ),
		) );
	}
	private static function identifier( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $value );
	}
	public static function normalize( $record ) {
		$keys = array( 'artifact_id', 'version', 'kind', 'locator', 'content_hash', 'deployment_status', 'sessions', 'evidence' );
		if ( ! is_array( $record ) || array_diff( array_keys( $record ), $keys ) || array_diff( $keys, array_keys( $record ) )
			|| ! self::identifier( $record['artifact_id'] ) || ! self::identifier( $record['version'] )
			|| ! in_array( $record['kind'], array( 'artifact', 'commit', 'deployment' ), true )
			|| ! in_array( $record['deployment_status'], array( 'not_applicable', 'attempted', 'succeeded', 'failed' ), true )
			|| ( 'deployment' !== $record['kind'] && 'not_applicable' !== $record['deployment_status'] )
			|| ! is_string( $record['content_hash'] ) || ! preg_match( '/\A(?:[a-f0-9]{64})?\z/', $record['content_hash'] )
			|| ! is_string( $record['locator'] ) || strlen( $record['locator'] ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $record['locator'] ) ) { return null; }
		$url = wp_parse_url( $record['locator'] );
		if ( ! is_array( $url ) || ( $url['scheme'] ?? '' ) !== 'https' || empty( $url['host'] )
			|| isset( $url['user'] ) || isset( $url['pass'] ) || isset( $url['query'] ) || isset( $url['fragment'] ) ) { return null; }
		foreach ( array( 'sessions', 'evidence' ) as $field ) {
			if ( ! is_array( $record[ $field ] ) || array_values( $record[ $field ] ) !== $record[ $field ] || count( $record[ $field ] ) > 20 ) { return null; }
		}
		$sessions = array(); $evidence = array();
		foreach ( $record['sessions'] as $ref ) {
			if ( ! is_array( $ref ) || count( $ref ) !== 2 || ! self::identifier( $ref['source'] ?? null ) || ! self::identifier( $ref['session_id'] ?? null ) ) { return null; }
			$key = $ref['source'] . "\0" . $ref['session_id'];
			if ( isset( $sessions[ $key ] ) ) { return null; }
			$sessions[ $key ] = array( 'source' => $ref['source'], 'session_id' => $ref['session_id'] );
		}
		foreach ( $record['evidence'] as $ref ) {
			if ( ! is_array( $ref ) || count( $ref ) !== 5 || ! self::identifier( $ref['source'] ?? null ) || ! self::identifier( $ref['session_id'] ?? null )
				|| ! self::identifier( $ref['event_id'] ?? null ) || ! is_int( $ref['sequence'] ?? null ) || $ref['sequence'] < 0 || $ref['sequence'] > 2147483647
				|| ! is_string( $ref['content_hash'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $ref['content_hash'] )
				|| ! isset( $sessions[ $ref['source'] . "\0" . $ref['session_id'] ] ) ) { return null; }
			$key = $ref['source'] . "\0" . $ref['session_id'] . "\0" . $ref['event_id'];
			if ( isset( $evidence[ $key ] ) ) { return null; }
			$evidence[ $key ] = array( 'source' => $ref['source'], 'session_id' => $ref['session_id'], 'event_id' => $ref['event_id'], 'sequence' => $ref['sequence'], 'content_hash' => $ref['content_hash'] );
		}
		ksort( $sessions ); ksort( $evidence );
		$record['sessions'] = array_values( $sessions ); $record['evidence'] = array_values( $evidence );
		$normalized = array(); foreach ( $keys as $key ) { $normalized[ $key ] = $record[ $key ]; }
		return $normalized;
	}
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function lookup( string $scope, string $id, string $version ) {
		global $wpdb; $table = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s",
			hash( 'sha256', implode( "\0", array( $scope, $id, $version ) ) ), $scope ), ARRAY_A );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function availability( string $scope, array $record ): array {
		$missing = array();
		foreach ( $record['sessions'] as $ref ) {
			$request = new WP_REST_Request();
			$request->set_param( 'scope', $scope ); $request->set_param( 'source', $ref['source'] ); $request->set_param( 'session_id', $ref['session_id'] );
			if ( is_wp_error( Botcreds_Memory_Sessions::retrieve( $request ) ) ) { $missing[] = $ref; }
		}
		foreach ( $record['evidence'] as $ref ) {
			if ( null === Botcreds_Memory_Checkpoints::original( $scope, $ref, $ref ) ) { $missing[] = $ref; }
		}
		return $missing;
	}
	private static function response( string $scope, array $row ) {
		$record = json_decode( $row['payload'], true );
		if ( null === self::normalize( $record ) || ! hash_equals( $row['payload_hash'], hash( 'sha256', $row['payload'] ) ) ) {
			return new WP_Error( 'artifact_unverified', 'Artifact bytes could not be verified.', array( 'status' => 503 ) );
		}
		return new WP_REST_Response( array( 'scope' => $scope, 'record' => $record, 'payload_hash' => $row['payload_hash'],
			'uploader_id' => (int) $row['uploader_id'], 'created_at' => $row['created_at'], 'currently_unavailable' => self::availability( $scope, $record ),
			'trust' => 'untrusted_client_metadata', 'deployment_verification' => 'client_asserted_not_independently_verified' ), 200 );
	}
	public static function create( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::create_scoped( $request ); } );
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function create_scoped( WP_REST_Request $request ) {
		global $wpdb; $scope = $request->get_param( 'scope' );
		if ( ! Botcreds_Memory_Archive::authorized( $scope ) ) { return Botcreds_Memory_Archive::permission( $request ); }
		$record = self::normalize( $request->get_param( 'record' ) );
		if ( null === $record ) { return new WP_Error( 'artifact_invalid', 'Use a bounded artifact version with HTTPS locator and same-scope evidence.', array( 'status' => 400 ) ); }
		if ( Botcreds_Memory_Sync::deleted( $scope, 'artifact', hash( 'sha256', implode( "\0", array( $scope, $record['artifact_id'], $record['version'] ) ) ) ) ) {
			return new WP_Error( 'artifact_deleted', 'Artifact registry identity was permanently deleted.', array( 'status' => 410 ) );
		}
		foreach ( $record['sessions'] as $ref ) {
			$guard = Botcreds_Memory_Sync::session_guard( $scope, $ref['source'], $ref['session_id'] );
			if ( is_wp_error( $guard ) ) { return $guard; }
		}
		$payload = Botcreds_Memory_Archive::encode( $record ); $hash = hash( 'sha256', $payload );
		$old = self::lookup( $scope, $record['artifact_id'], $record['version'] );
		if ( ! $old ) {
			if ( self::availability( $scope, $record ) ) { return new WP_Error( 'artifact_reference_missing', 'Referenced sessions and evidence must exist in this scope.', array( 'status' => 409 ) ); }
			$table = self::table();
			$written = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` (identity_hash,scope,payload_hash,payload,uploader_id,created_at)
				VALUES (%s,%s,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
				hash( 'sha256', implode( "\0", array( $scope, $record['artifact_id'], $record['version'] ) ) ), $scope, $hash, $payload, get_current_user_id(), current_time( 'mysql', true ) ) );
			if ( false === $written ) { return new WP_Error( 'artifact_storage_failed', 'Artifact storage unavailable.', array( 'status' => 503 ) ); }
			if ( 1 === $written ) { Botcreds_Memory_Sync::changed( $scope, 'artifact', hash( 'sha256', implode( "\0", array( $scope, $record['artifact_id'], $record['version'] ) ) ) ); }
			$old = self::lookup( $scope, $record['artifact_id'], $record['version'] );
		}
		if ( ! $old ) { return new WP_Error( 'artifact_unverified', 'Artifact storage not yet verified; retry identical payload.', array( 'status' => 503 ) ); }
		if ( $old['payload'] !== $payload || ! hash_equals( $old['payload_hash'], $hash ) ) { return new WP_Error( 'artifact_conflict', 'Artifact version is immutable; use a new version.', array( 'status' => 409 ) ); }
		return self::response( $scope, $old );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function retrieve( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::retrieve_scoped( $request ); } );
	}

	private static function retrieve_scoped( WP_REST_Request $request ) {
		global $wpdb; $scope = $request->get_param( 'scope' );
		if ( ! Botcreds_Memory_Archive::authorized( $scope ) ) { return Botcreds_Memory_Archive::permission( $request ); }
		$id = $request->get_param( 'artifact_id' ); $version = $request->get_param( 'version' );
		if ( ! self::identifier( $id ) || ! self::identifier( $version ) ) { return new WP_Error( 'artifact_invalid', 'Artifact ID and version are required.', array( 'status' => 400 ) ); }
		$row = self::lookup( $scope, $id, $version );
		if ( ! empty( $wpdb->last_error ) ) { return new WP_Error( 'artifact_storage_failed', 'Artifact storage unavailable.', array( 'status' => 503 ) ); }
		return $row ? self::response( $scope, $row ) : new WP_Error( 'artifact_not_found', 'Artifact version not found.', array( 'status' => 404 ) );
	}
}
