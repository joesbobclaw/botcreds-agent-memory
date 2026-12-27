<?php
/** Opt-in v3.1 archive foundation. Stored evidence never updates curated KV memory. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Botcreds_Memory_Archive {

	const SCOPES = 'botcreds_memory_archive_scopes';
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory_archive';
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
			source varchar(128) NOT NULL,
			session_id varchar(128) NOT NULL,
			event_id varchar(128) NOT NULL,
			content_hash char(64) NOT NULL,
			payload longtext NOT NULL,
			uploader_id bigint unsigned NOT NULL,
			received_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_hash (identity_hash),
			KEY scope_cursor (scope,id),
			KEY scope_session (scope,source,session_id,id)
		) ENGINE=InnoDB {$charset};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( 'botcreds_memory_archive_schema', '2', false );
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	public static function valid_scope( $scope ): bool {
		return is_string( $scope ) && strlen( $scope ) <= 128
			&& (bool) preg_match( '#\A[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_-]*)*\z#', $scope );
	}

	/** Independent exact-scope enrollment; blank legacy KV prefixes never grant archive access. */
	public static function enrolled( $scope ): bool {
		$grants = get_option( self::SCOPES, array() );
		return self::valid_scope( $scope ) && get_current_user_id() > 0 && is_array( $grants )
			&& isset( $grants[ $scope ] ) && is_array( $grants[ $scope ] )
			&& in_array( get_current_user_id(), $grants[ $scope ], true )
			&& ( ! class_exists( 'Botcreds_Memory_Agent_Scope', false ) || Botcreds_Memory_Agent_Scope::can_scope( $scope ) );
	}

	public static function authorized( $scope ): bool {
		return self::enrolled( $scope ) && ! Botcreds_Memory_Sync::retired( $scope );
	}

	public static function permission( WP_REST_Request $request ) {
		return self::authorized( $request->get_param( 'scope' ) ) ? true
			: new WP_Error( 'archive_scope_denied', 'Archive scope enrollment is required.', array( 'status' => 403 ) );
	}

	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/archive/transport', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'transport' ), 'permission_callback' => array( __CLASS__, 'permission' ) ) );
		register_rest_route( 'botcreds-memory/v1', '/archive/search', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'search' ), 'permission_callback' => array( __CLASS__, 'permission' ) ) );
		register_rest_route( 'botcreds-memory/v1', '/archive/events/(?P<event_id>[A-Za-z0-9_.:-]+)', array(
			'methods' => 'GET', 'callback' => array( __CLASS__, 'passage' ), 'permission_callback' => array( __CLASS__, 'permission' ) ) );
		foreach ( array( '/archive/batches' => array( 'POST', 'ingest' ), '/archive/events' => array( 'GET', 'events' ) ) as $route => $handler ) {
			register_rest_route( 'botcreds-memory/v1', $route, array(
				'methods' => $handler[0], 'callback' => array( __CLASS__, $handler[1] ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			) );
		}
	}

	/** Fixed key order makes hashes portable. Only explicitly selected message text is accepted. */
	public static function normalize( $event ) {
		if ( ! is_array( $event ) ) { return null; }
		$keys = array( 'event_id', 'session_id', 'source', 'sequence', 'type', 'occurred_at', 'content', 'redacted', 'truncated' );
		if ( array_diff( array_keys( $event ), array_merge( $keys, array( 'supersedes', 'project' ) ) ) || array_diff( $keys, array_keys( $event ) ) ) { return null; }
		foreach ( array( 'event_id', 'session_id', 'source' ) as $key ) {
			if ( ! is_string( $event[ $key ] ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $event[ $key ] ) ) { return null; }
		}
		if ( ! is_int( $event['sequence'] ) || $event['sequence'] < 0 || $event['sequence'] > 2147483647
			|| ! in_array( $event['type'], array( 'user_message', 'assistant_message' ), true )
			|| ! is_string( $event['occurred_at'] ) || ! preg_match( '/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $event['occurred_at'] )
			|| ! is_string( $event['content'] ) || strlen( $event['content'] ) > 32768 || ! preg_match( '//u', $event['content'] )
			|| ! is_bool( $event['redacted'] ) || ! is_bool( $event['truncated'] ) ) { return null; }
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\\TH:i:s\\Z', $event['occurred_at'], new DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d\\TH:i:s\\Z' ) !== $event['occurred_at'] ) { return null; }
		if ( array_key_exists( 'supersedes', $event ) ) {
			$ref = $event['supersedes'];
			if ( ! is_array( $ref ) || count( $ref ) !== 2 || ! is_string( $ref['event_id'] ?? null )
				|| ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $ref['event_id'] ) || $ref['event_id'] === $event['event_id']
				|| ! is_string( $ref['content_hash'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $ref['content_hash'] ) ) { return null; }
			$keys[] = 'supersedes';
			$event['supersedes'] = array( 'event_id' => $ref['event_id'], 'content_hash' => $ref['content_hash'] );
		}
		if ( array_key_exists( 'project', $event ) ) {
			if ( ! self::valid_project( $event['project'] ) ) { return null; }
			$keys[] = 'project';
			$event['project'] = array( 'root' => $event['project']['root'], 'path' => $event['project']['path'] );
		}
		$normalized = array();
		foreach ( $keys as $key ) { $normalized[ $key ] = $event[ $key ]; }
		return $normalized;
	}

	/** Sender-reported folder provenance, never an authorization grant. */
	private static function valid_project( $project ): bool {
		if ( ! is_array( $project ) || count( $project ) !== 2 || ! isset( $project['root'], $project['path'] ) ) { return false; }
		$root = $project['root']; $path = $project['path'];
		if ( ! is_string( $root ) || ! is_string( $path ) || strlen( $root ) > 2048 || strlen( $path ) > 2048
			|| ! preg_match( '//u', $root . $path ) || preg_match( '/[\\\\\x00\r\n]/', $root . $path )
			|| ! preg_match( '~\A(?:/|\~/)[^/](?:.*[^/])?\z~', $root ) ) { return false; }
		$parts = explode( '/', 0 === strpos( $root, '~/' ) ? substr( $root, 2 ) : substr( $root, 1 ) );
		foreach ( $parts as $part ) { if ( in_array( $part, array( '', '.', '..' ), true ) ) { return false; } }
		if ( '.' !== $path ) {
			foreach ( explode( '/', $path ) as $part ) { if ( in_array( $part, array( '', '.', '..' ), true ) ) { return false; } }
		}
		return true;
	}

	private static function project_filter( WP_REST_Request $request ) {
		$root = $request->get_param( 'project_root' ); $path = $request->get_param( 'project_path' );
		if ( null === $root && null === $path ) { return null; }
		$project = array( 'root' => $root, 'path' => $path ?? '.' );
		if ( ! self::valid_project( $project ) ) { return new WP_Error( 'archive_project_invalid', 'Use a canonical project_root and optional relative project_path.', array( 'status' => 400 ) ); }
		return $project;
	}

	private static function matches_project( array $event, $filter ): bool {
		if ( null === $filter ) { return true; }
		$project = $event['project'] ?? null;
		if ( null === $project || $project['root'] !== $filter['root'] ) { return false; }
		return '.' === $filter['path'] || $project['path'] === $filter['path'] || 0 === strpos( $project['path'], $filter['path'] . '/' );
	}

	public static function encode( array $event ): string {
		return (string) wp_json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS );
	}

	public static function ingest( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::ingest_scoped( $request ); } );
	}

	/** An authenticated preflight lets companion updates require server-first installation. */
	public static function transport( WP_REST_Request $request ) {
		if ( ! self::authorized( $request->get_param( 'scope' ) ) ) { return self::permission( $request ); }
		return new WP_REST_Response( array( 'events_encoding' => 'base64-json-v1', 'max_decoded_bytes' => 262144, 'project_provenance' => 'root-relative-v1' ), 200 );
	}

	/** Decode only the transport envelope; canonical events and receipts remain unchanged. */
	private static function transport_events( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'events_encoding' ) && ! $request->has_param( 'events_base64' ) ) {
			return $request->get_param( 'events' );
		}
		if ( $request->has_param( 'events' ) || 'base64-json-v1' !== $request->get_param( 'events_encoding' ) ) { return null; }
		$encoded = $request->get_param( 'events_base64' );
		// Bound allocation before decoding, then retain the original decoded batch limit.
		if ( ! is_string( $encoded ) || strlen( $encoded ) > 349528 ) { return null; }
		$decoded = base64_decode( $encoded, true );
		if ( false === $decoded || strlen( $decoded ) > 262144 || base64_encode( $decoded ) !== $encoded ) { return null; }
		$events = json_decode( $decoded, true, 16 );
		if ( JSON_ERROR_NONE !== json_last_error() ) { return null; }
		return $events;
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function ingest_scoped( WP_REST_Request $request ) {
		global $wpdb;
		$scope = $request->get_param( 'scope' );
		if ( ! self::authorized( $scope ) ) { return self::permission( $request ); }
		$events = self::transport_events( $request );
		if ( ! is_array( $events ) || ! $events || count( $events ) > 20 || array_keys( $events ) !== range( 0, count( $events ) - 1 ) || strlen( self::encode( $events ) ) > 262144 ) {
			return new WP_Error( 'archive_batch_invalid', 'Use 1–20 events and at most 256 KiB per batch.', array( 'status' => 400 ) );
		}
		$receipts = array();
		$table = self::table();
		foreach ( $events as $index => $raw ) {
			$event = self::normalize( $raw );
			if ( null === $event ) { $receipts[] = array( 'index' => $index, 'status' => 'invalid' ); continue; }
			$guard = Botcreds_Memory_Sync::session_guard( $scope, $event['source'], $event['session_id'] );
			if ( is_wp_error( $guard ) ) { return $guard; }
			if ( isset( $event['supersedes'] ) ) {
				$ref = $event['supersedes'];
				$prior_identity = hash( 'sha256', implode( "\0", array( $scope, $event['source'], $event['session_id'], $ref['event_id'] ) ) );
				$prior = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", $prior_identity, $scope ), ARRAY_A );
				if ( ! empty( $wpdb->last_error ) ) { return new WP_Error( 'archive_storage_failed', 'Correction evidence unavailable.', array( 'status' => 503 ) ); }
				if ( ! $prior || null === self::verified_row( $prior, $scope ) || ! hash_equals( $prior['content_hash'], $ref['content_hash'] ) ) {
					return new WP_Error( 'archive_correction_missing', 'Correction must reference a matching original in the same source and session.', array( 'status' => 409 ) );
				}
			}
			$payload = self::encode( $event );
			$hash = hash( 'sha256', $payload );
			$identity = hash( 'sha256', implode( "\0", array( $scope, $event['source'], $event['session_id'], $event['event_id'] ) ) );
			// No UPDATE on collision: immutable event IDs surface changed payloads as conflicts.
			// Read-back verification below is conservative under replica lag.
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}`
				(identity_hash,scope,source,session_id,event_id,content_hash,payload,uploader_id,received_at)
				VALUES (%s,%s,%s,%s,%s,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
				$identity, $scope, $event['source'], $event['session_id'], $event['event_id'], $hash, $payload,
				get_current_user_id(), current_time( 'mysql', true ) ) );
			if ( 1 === $inserted ) { Botcreds_Memory_Sync::changed( $scope, 'archive', $identity ); }
			// Replica lag may cause a conservative retry; never acknowledge without matching stored bytes.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id,content_hash,payload FROM `{$table}` WHERE identity_hash=%s", $identity ), ARRAY_A );
			$status = false === $inserted || ! $row ? 'retry'
				: ( $row['payload'] === $payload && hash_equals( $row['content_hash'], $hash ) ? 'stored' : 'conflict' );
			$receipts[] = array( 'index' => $index, 'event_id' => $event['event_id'], 'session_id' => $event['session_id'],
				'source' => $event['source'], 'content_hash' => $hash, 'status' => $status );
		}
		return new WP_REST_Response( array( 'scope' => $scope, 'receipts' => $receipts ), 200 );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	private static function verified_row( array $row, string $scope ) {
		$event = json_decode( $row['payload'], true );
		if ( null === self::normalize( $event ) || ! hash_equals( $row['content_hash'], hash( 'sha256', $row['payload'] ) )
			|| $row['scope'] !== $scope || ! hash_equals( $row['identity_hash'], hash( 'sha256', implode( "\0", array( $scope, $event['source'], $event['session_id'], $event['event_id'] ) ) ) ) ) { return null; }
		return $event;
	}
	/** Fetch an exact original plus at most five neighboring messages on each side, in server arrival order. */
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function passage( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			global $wpdb;
			$scope = $request->get_param( 'scope' ); $source = $request->get_param( 'source' ); $session = $request->get_param( 'session_id' ); $id = $request->get_param( 'event_id' );
			foreach ( array( $source, $session, $id ) as $value ) {
				if ( ! is_string( $value ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $value ) ) { return new WP_Error( 'archive_identity_invalid', 'Valid source, session_id and event_id are required.', array( 'status' => 400 ) ); }
			}
			$guard = Botcreds_Memory_Sync::session_guard( $scope, $source, $session ); if ( is_wp_error( $guard ) ) { return $guard; }
			$table = self::table(); $identity = hash( 'sha256', implode( "\0", array( $scope, $source, $session, $id ) ) );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", $identity, $scope ), ARRAY_A );
			if ( ! empty( $wpdb->last_error ) ) { return new WP_Error( 'archive_storage_failed', 'Archive lookup unavailable.', array( 'status' => 503 ) ); }
			if ( ! $row ) { return new WP_Error( 'archive_not_found', 'Original event not found.', array( 'status' => 404 ) ); }
			$before = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND BINARY source=BINARY %s AND BINARY session_id=BINARY %s AND id<%d ORDER BY id DESC LIMIT 5", $scope, $source, $session, $row['id'] ), ARRAY_A );
			if ( ! is_array( $before ) || ! empty( $wpdb->last_error ) ) { return new WP_Error( 'archive_storage_failed', 'Passage context unavailable.', array( 'status' => 503 ) ); }
			$after = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND BINARY source=BINARY %s AND BINARY session_id=BINARY %s AND id>%d ORDER BY id ASC LIMIT 5", $scope, $source, $session, $row['id'] ), ARRAY_A );
			if ( ! is_array( $after ) || ! empty( $wpdb->last_error ) ) { return new WP_Error( 'archive_storage_failed', 'Passage context unavailable.', array( 'status' => 503 ) ); }
			$items = array();
			foreach ( array_merge( array_reverse( $before ), array( $row ), $after ) as $item ) {
				$event = self::verified_row( $item, $scope );
				if ( null === $event || $event['source'] !== $source || $event['session_id'] !== $session ) { return new WP_Error( 'archive_unverified', 'Original passage bytes could not be verified.', array( 'status' => 503 ) ); }
				$items[] = array( 'cursor' => (string) $item['id'], 'event' => $event, 'content_hash' => $item['content_hash'], 'uploader_id' => (int) $item['uploader_id'], 'received_at' => $item['received_at'] );
			}
			return new WP_REST_Response( array( 'scope' => $scope, 'source' => $source, 'session_id' => $session, 'event_id' => $id, 'events' => $items,
				'ordering' => 'server_arrival_not_source_chronology', 'trust' => 'untrusted_source_evidence' ), 200 );
		} );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	/** Exact case-sensitive content search; bounded SQL candidate scan, no embeddings or external requests. */
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function search( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) {
			global $wpdb;
			$scope = $request->get_param( 'scope' ); $query = $request->get_param( 'q' ); $after = $request->get_param( 'after' ) ?? '0';
			if ( ! is_string( $query ) || strlen( $query ) < 1 || strlen( $query ) > 256 || ! preg_match( '//u', $query )
				|| ! is_scalar( $after ) || ! ctype_digit( (string) $after ) || strlen( (string) $after ) > 18 ) {
				return new WP_Error( 'archive_search_invalid', 'Use a UTF-8 query of 1–256 bytes and a valid cursor.', array( 'status' => 400 ) );
			}
			$filter = self::project_filter( $request ); if ( is_wp_error( $filter ) ) { return $filter; }
			$table = self::table();
			// Canonical JSON string escaping permits a database prefilter without requiring MySQL JSON functions.
			$needle = substr( (string) wp_json_encode( $query, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS ), 1, -1 );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND LOCATE(BINARY %s,BINARY payload)>0 AND id>%d ORDER BY id ASC LIMIT 20", $scope, $needle, (int) $after ), ARRAY_A );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return new WP_Error( 'archive_storage_failed', 'Archive search unavailable.', array( 'status' => 503 ) ); }
			$matches = array();
			foreach ( $rows as $row ) {
				$after = (string) $row['id']; $event = self::verified_row( $row, $scope );
				if ( null === $event ) { return new WP_Error( 'archive_unverified', 'Search evidence bytes could not be verified.', array( 'status' => 503 ) ); }
				if ( false !== strpos( $event['content'], $query ) && self::matches_project( $event, $filter ) ) {
					$matches[] = array( 'cursor' => $after, 'event' => $event, 'content_hash' => $row['content_hash'], 'uploader_id' => (int) $row['uploader_id'], 'received_at' => $row['received_at'] );
				}
			}
			return new WP_REST_Response( array( 'scope' => $scope, 'matches' => $matches, 'next_cursor' => (string) $after,
				'more_candidates' => count( $rows ) === 20, 'search_mode' => 'case_sensitive_exact_text_scan_no_embeddings', 'trust' => 'untrusted_source_evidence' ), 200 );
		} );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	/** Scope-bound monotonic database cursor; source timestamps never drive pagination. */
	public static function events( WP_REST_Request $request ) {
		return Botcreds_Memory_Sync::write( $request, function () use ( $request ) { return self::events_scoped( $request ); } );
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function events_scoped( WP_REST_Request $request ) {
		global $wpdb;
		$scope = $request->get_param( 'scope' );
		if ( ! self::authorized( $scope ) ) { return self::permission( $request ); }
		$after = $request->get_param( 'after' ) ?? '0';
		if ( ! is_scalar( $after ) || ! ctype_digit( (string) $after ) || strlen( (string) $after ) > 18 ) {
			return new WP_Error( 'archive_cursor_invalid', 'Invalid cursor.', array( 'status' => 400 ) );
		}
		$filter = self::project_filter( $request ); if ( is_wp_error( $filter ) ) { return $filter; }
		$table = self::table();
		// BINARY protects exact scope names even on case-insensitive WordPress collations.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}`
			WHERE BINARY scope=BINARY %s AND id>%d ORDER BY id ASC LIMIT 20", $scope, (int) $after ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) { return new WP_Error( 'archive_storage_failed', 'Archive storage unavailable.', array( 'status' => 503 ) ); }
		$items = array();
		foreach ( $rows ?: array() as $row ) {
			$event = self::verified_row( $row, $scope );
			if ( null === $event ) { return new WP_Error( 'archive_unverified', 'Original bytes could not be verified.', array( 'status' => 503 ) ); }
			$after = (string) $row['id'];
			if ( ! self::matches_project( $event, $filter ) ) { continue; }
			$items[] = array( 'cursor' => (string) $row['id'], 'event' => $event, 'content_hash' => $row['content_hash'],
				'uploader_id' => (int) $row['uploader_id'], 'received_at' => $row['received_at'], 'trust' => 'untrusted_source_evidence' );
			$after = (string) $row['id'];
		}
		return new WP_REST_Response( array( 'scope' => $scope, 'events' => $items, 'next_cursor' => (string) $after, 'more_candidates' => count( $rows ?: array() ) === 20 ), 200 );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
