<?php
/** Transactional scope lifecycle and non-content change receipts. No background capture is enabled here. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Botcreds_Memory_Sync {
	private static $active_scope = null;
	public static function table(): string { global $wpdb; return $wpdb->prefix . 'botcreds_memory_scopes'; }
	public static function changes_table(): string { global $wpdb; return $wpdb->prefix . 'botcreds_memory_changes'; }
	private static function content_tables(): array {
		global $wpdb;

		$suffixes = array( 'archive', 'checkpoints', 'sessions', 'artifacts' );
		if ( class_exists( 'Botcreds_Memory_Proposals', false ) ) { $suffixes[] = 'proposals'; }
		return array_map( function ( $suffix ) use ( $wpdb ) { return $wpdb->prefix . 'botcreds_memory_' . $suffix; }, $suffixes );
	}
	// Schema setup uses fixed plugin-owned table identifiers; WordPress has no custom-table schema/cache API.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	public static function install(): void {
		global $wpdb; $table = self::table(); $changes = self::changes_table(); $charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			scope_hash char(64) NOT NULL,
			scope varchar(128) NOT NULL,
			retired tinyint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (scope_hash)
		) ENGINE=InnoDB {$charset};" );
		dbDelta( "CREATE TABLE {$changes} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			scope varchar(128) NOT NULL,
			resource varchar(16) NOT NULL,
			identity_hash char(64) NOT NULL,
			operation varchar(16) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY scope_cursor (scope,id),
			KEY tombstone (scope,resource,identity_hash,operation)
		) ENGINE=InnoDB {$charset};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table
			&& $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $changes ) ) ) === $changes ) {
			update_option( 'botcreds_memory_sync_schema', '2', false );
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	private static function retired_state( string $scope ) {
		global $wpdb; $table = self::table();
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT retired FROM `{$table}` WHERE scope_hash=%s AND BINARY scope=BINARY %s", hash( 'sha256', $scope ), $scope ) );
		return ! empty( $wpdb->last_error ) ? null : (int) $value === 1;
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function retired( string $scope ): bool {
		// Authorization fails closed on lookup errors; a feed must distinguish errors from actual deletion.
		return self::retired_state( $scope ) !== false;
	}

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	private static function transactional(): bool {
		global $wpdb;
		$tables = array_merge( self::content_tables(), array( self::table(), self::changes_table() ) );
		if ( class_exists( 'Botcreds_Memory_Applications', false ) ) { $tables = array_merge( $tables, array( Botcreds_Memory_DB::table_name(), Botcreds_Memory_DB::revisions_table_name(), Botcreds_Memory_DB::relationships_table_name() ) ); }
		foreach ( $tables as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
			if ( ! is_string( $engine ) || strtolower( $engine ) !== 'innodb' ) { return false; }
		}
		return true;
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	/** All archive/index mutations and purge take the same scope row lock. */
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function write( WP_REST_Request $request, callable $callback, bool $retirement = false ) {
		global $wpdb; $scope = $request->get_param( 'scope' );
		if ( ! Botcreds_Memory_Archive::enrolled( $scope ) ) { return Botcreds_Memory_Archive::permission( $request ); }
		if ( null !== self::$active_scope ) {
			return self::$active_scope === $scope && ! $retirement ? $callback()
				: new WP_Error( 'sync_nested_scope_denied', 'Nested scope changes are not allowed.', array( 'status' => 503 ) );
		}
		if ( ! self::transactional() ) { return new WP_Error( 'sync_engine_required', 'Sync requires all managed tables to use InnoDB.', array( 'status' => 503 ) ); }
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return new WP_Error( 'sync_storage_failed', 'Could not begin sync transaction.', array( 'status' => 503 ) ); }
		$table = self::table();
		try {
			$locked = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` (scope_hash,scope,retired) VALUES (%s,%s,0) ON DUPLICATE KEY UPDATE scope_hash=scope_hash", hash( 'sha256', $scope ), $scope ) );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT retired FROM `{$table}` WHERE scope_hash=%s AND BINARY scope=BINARY %s FOR UPDATE", hash( 'sha256', $scope ), $scope ), ARRAY_A );
			if ( false === $locked || ! $row || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'scope lock failed' ); }
			if ( (int) $row['retired'] === 1 && ! $retirement ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'archive_scope_retired', 'This scope was permanently retired.', array( 'status' => 410 ) );
			}
			self::$active_scope = $scope;
			$result = $callback();
			if ( is_wp_error( $result ) ) { $wpdb->query( 'ROLLBACK' ); return $result; }
			if ( false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException( 'commit unverified' ); }
			return $result;
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'sync_storage_failed', 'Sync transaction failed; retry the same operation.', array( 'status' => 503 ) );
		} finally {
			self::$active_scope = null;
		}
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	/** Called only inside a scope write transaction; failure prevents acknowledgment. */
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function changed( string $scope, string $resource, string $identity, string $operation = 'stored' ): void {
		global $wpdb; $table = self::changes_table();
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` (scope,resource,identity_hash,operation,created_at) VALUES (%s,%s,%s,%s,%s)",
			$scope, $resource, $identity, $operation, current_time( 'mysql', true ) ) ) ) { throw new RuntimeException( 'change receipt failed' ); }
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	/** Permanent non-content markers live in the unpruned change journal. Call under the scope barrier. */
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function deleted( string $scope, string $resource, string $identity ): bool {
		global $wpdb; $table = self::changes_table();
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE BINARY scope=BINARY %s AND resource=%s AND identity_hash=%s AND operation='deleted' LIMIT 1", $scope, $resource, $identity ) );
		if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'deletion state unavailable' ); }
		return null !== $found;
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function session_identity( string $scope, string $source, string $session_id ): string {
		return hash( 'sha256', implode( "\0", array( $scope, $source, $session_id ) ) );
	}
	public static function session_guard( string $scope, string $source, string $session_id ) {
		return self::deleted( $scope, 'session', self::session_identity( $scope, $source, $session_id ) )
			? new WP_Error( 'session_deleted', 'Conversation was permanently deleted; use a new session identity.', array( 'status' => 410 ) ) : true;
	}
	/** Enrolled trusted participants may delete a conversation, but not retire the entire scope. */
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function delete_session( WP_REST_Request $request ) {
		$permission = Botcreds_Memory_Archive::permission( $request ); if ( is_wp_error( $permission ) ) { return $permission; }
		$scope = $request->get_param( 'scope' ); $source = $request->get_param( 'source' ); $session = $request->get_param( 'session_id' );
		foreach ( array( $source, $session ) as $id ) {
			if ( ! is_string( $id ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $id ) ) {
				return new WP_Error( 'session_invalid', 'Valid source and session_id are required.', array( 'status' => 400 ) );
			}
		}
		if ( $request->get_param( 'confirm_session_id' ) !== $session ) {
			return new WP_Error( 'sync_confirmation_required', 'confirm_session_id must exactly match session_id.', array( 'status' => 400 ) );
		}
		return self::write( $request, function () use ( $scope, $source, $session ) {
			global $wpdb;
			$identity = self::session_identity( $scope, $source, $session );
			if ( ! self::deleted( $scope, 'session', $identity ) ) {
				if ( class_exists( 'Botcreds_Memory_Proposals', false ) ) { Botcreds_Memory_Proposals::purge_session( $scope, $source, $session ); }
				// Stream associated records in bounded pages. Hash verification precedes any destructive write.
				foreach ( array( 'checkpoint' => Botcreds_Memory_Checkpoints::table(), 'artifact' => Botcreds_Memory_Artifacts::table() ) as $kind => $table ) {
					$after = 0;
					do {
						$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND id>%d ORDER BY id ASC LIMIT 100", $scope, $after ), ARRAY_A );
						if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'derivative lookup failed' ); }
						foreach ( $rows as $row ) {
							$after = (int) $row['id']; $field = 'checkpoint' === $kind ? 'manifest' : 'payload';
							$record = json_decode( $row[ $field ], true );
							$valid = 'checkpoint' === $kind ? Botcreds_Memory_Checkpoints::normalize( $record ) : Botcreds_Memory_Artifacts::normalize( $record );
							if ( null === $valid || ! hash_equals( $row[ $field . '_hash' ], hash( 'sha256', $row[ $field ] ) ) ) { throw new RuntimeException( 'derivative unverified' ); }
							$refs = 'checkpoint' === $kind ? array( $record ) : $record['sessions'];
							foreach ( $refs as $ref ) {
								if ( $ref['source'] === $source && $ref['session_id'] === $session ) {
									if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE BINARY scope=BINARY %s AND identity_hash=%s", $scope, $row['identity_hash'] ) ) ) { throw new RuntimeException( 'derivative purge failed' ); }
									self::changed( $scope, $kind, $row['identity_hash'], 'deleted' ); break;
								}
							}
						}
					} while ( count( $rows ) === 100 );
				}
				$table = Botcreds_Memory_Archive::table();
				if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE BINARY scope=BINARY %s AND BINARY source=BINARY %s AND BINARY session_id=BINARY %s", $scope, $source, $session ) ) ) { throw new RuntimeException( 'original purge failed' ); }
				$table = Botcreds_Memory_Sessions::table();
				if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE BINARY scope=BINARY %s AND identity_hash=%s", $scope, $identity ) ) ) { throw new RuntimeException( 'session purge failed' ); }
				self::changed( $scope, 'session', $identity, 'deleted' );
			}
			return new WP_REST_Response( array( 'scope' => $scope, 'session_identity_hash' => $identity, 'status' => 'deleted',
				'managed_content_purged' => true, 'curated_memories' => 'unchanged', 'external_artifacts_and_backups' => 'not_purged' ), 200 );
		} );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/sync/delete-session', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'delete_session' ),
			'permission_callback' => array( 'Botcreds_Memory_Archive', 'permission' ) ) );
		register_rest_route( 'botcreds-memory/v1', '/sync/retire', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'retire' ),
			'permission_callback' => array( __CLASS__, 'admin_permission' ) ) );
		register_rest_route( 'botcreds-memory/v1', '/sync/status', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'status' ),
			'permission_callback' => array( __CLASS__, 'feed_permission' ) ) );
		register_rest_route( 'botcreds-memory/v1', '/changes', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'changes' ),
			'permission_callback' => array( __CLASS__, 'feed_permission' ) ) );
	}
	public static function admin_permission( WP_REST_Request $request ) {
		return current_user_can( 'manage_options' ) && Botcreds_Memory_Archive::enrolled( $request->get_param( 'scope' ) ) ? true
			: new WP_Error( 'sync_admin_required', 'An enrolled administrator is required.', array( 'status' => 403 ) );
	}
	public static function feed_permission( WP_REST_Request $request ) {
		return Botcreds_Memory_Archive::enrolled( $request->get_param( 'scope' ) ) ? true
			: new WP_Error( 'archive_scope_denied', 'Archive scope enrollment is required.', array( 'status' => 403 ) );
	}
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function retire( WP_REST_Request $request ) {
		$permission = self::admin_permission( $request ); if ( is_wp_error( $permission ) ) { return $permission; }
		$scope = $request->get_param( 'scope' );
		if ( $request->get_param( 'confirm_scope' ) !== $scope ) { return new WP_Error( 'sync_confirmation_required', 'confirm_scope must exactly match scope.', array( 'status' => 400 ) ); }
		return self::write( $request, function () use ( $scope ) {
			global $wpdb; $table = self::table();
			// Replays purge again safely; retirement is permanent even if a delayed uploader retries.
			if ( class_exists( 'Botcreds_Memory_Applications', false ) ) { Botcreds_Memory_Applications::purge_scope( $scope ); }
			foreach ( self::content_tables() as $content ) {
				if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `{$content}` WHERE BINARY scope=BINARY %s", $scope ) ) ) { throw new RuntimeException( 'purge failed' ); }
			}
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET retired=1 WHERE scope_hash=%s AND BINARY scope=BINARY %s", hash( 'sha256', $scope ), $scope ) ) ) { throw new RuntimeException( 'retirement failed' ); }
			self::changed( $scope, 'scope', hash( 'sha256', $scope ), 'retired' );
			return new WP_REST_Response( array( 'scope' => $scope, 'status' => 'retired', 'managed_content_purged' => true,
				'backup_copies' => 'not_purged_by_this_operation', 'disconnected_clients' => 'must_pull_retirement_before_upload' ), 200 );
		}, true );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function status( WP_REST_Request $request ) {
		$permission = self::feed_permission( $request ); if ( is_wp_error( $permission ) ) { return $permission; }
		$scope = $request->get_param( 'scope' );
		return self::write( $request, function () use ( $scope ) {
			global $wpdb; $counts = array();
			foreach ( self::content_tables() as $table ) {
				$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE BINARY scope=BINARY %s", $scope ) );
				if ( null === $count || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'count unavailable' ); }
				$counts[ substr( $table, strlen( $wpdb->prefix . 'botcreds_memory_' ) ) ] = (int) $count;
			}
			$table = self::changes_table();
			$cursor = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(id),0) FROM `{$table}` WHERE BINARY scope=BINARY %s", $scope ) );
			$retired = self::retired_state( $scope );
			if ( null === $cursor || null === $retired || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'status unavailable' ); }
			return new WP_REST_Response( array( 'scope' => $scope, 'retired' => $retired, 'stored_counts' => $counts,
				'last_change_cursor' => (string) $cursor, 'indexing' => 'not_enabled', 'client_pending_uploads' => 'client_reports_separately',
				'capture_coverage' => 'not_assessed' ), 200 );
		}, true );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Identifiers are fixed plugin-owned tables; values are prepared. Uncached reads/writes preserve transactional deletion and receipt semantics.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	public static function changes( WP_REST_Request $request ) {
		global $wpdb;
		$permission = self::feed_permission( $request ); if ( is_wp_error( $permission ) ) { return $permission; }
		$scope = $request->get_param( 'scope' ); $after = $request->get_param( 'after' ) ?? '0';
		if ( ! is_scalar( $after ) || ! ctype_digit( (string) $after ) || strlen( (string) $after ) > 18 ) {
			return new WP_Error( 'sync_cursor_invalid', 'Invalid change cursor.', array( 'status' => 400 ) );
		}
		$processing = $request->get_param( 'include_processing' ) ?? '0';
		if ( ! in_array( $processing, array( '0', '1', 0, 1 ), true ) ) { return new WP_Error( 'sync_processing_invalid', 'include_processing must be 0 or 1.', array( 'status' => 400 ) ); }
		$table = self::changes_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,resource,identity_hash,operation,created_at FROM `{$table}` WHERE BINARY scope=BINARY %s AND id>%d AND (%d=1 OR resource<>'proposal') ORDER BY id ASC LIMIT 20", $scope, (int) $after, (int) $processing ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) { return new WP_Error( 'sync_storage_failed', 'Change feed unavailable.', array( 'status' => 503 ) ); }
		foreach ( $rows ?: array() as $row ) { $after = (string) $row['id']; }
		$retired = self::retired_state( $scope );
		if ( null === $retired ) { return new WP_Error( 'sync_storage_failed', 'Retirement state unavailable.', array( 'status' => 503 ) ); }
		return new WP_REST_Response( array( 'scope' => $scope, 'changes' => $rows ?: array(), 'next_cursor' => (string) $after, 'retired' => $retired ), 200 );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
