<?php
/** Durable embedding retry queue and bounded worker. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Botcreds_Memory_Backfill {
	const STATE = 'botcreds_memory_backfill_state';
	const HOOK = 'botcreds_memory_backfill_embeddings';
	const MAX_ATTEMPTS = 3;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory_embedding_jobs';
	}

	public static function install(): void {
		// Custom-table leases/coverage must use uncached database reads and writes. Identifiers are core-validated wpdb prefix plus fixed suffixes; SQL expressions are fixed and all variable values use prepare/CRUD formats.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			entry_id bigint unsigned NOT NULL,
			content_hash char(64) NOT NULL,
			attempts smallint unsigned NOT NULL DEFAULT 0,
			next_attempt bigint unsigned NOT NULL DEFAULT 0,
			last_error varchar(200) NOT NULL DEFAULT '',
			PRIMARY KEY  (entry_id),
			KEY next_attempt (next_attempt)
		) {$charset};" );
		// Separate marker: a failed queue migration must be attempted again.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( 'botcreds_memory_backfill_schema', '1', false );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static $lock_token = null;

	private static function acquire(): bool {
		// Custom-table leases/coverage must use uncached database reads and writes. Identifiers are core-validated wpdb prefix plus fixed suffixes; SQL expressions are fixed and all variable values use prepare/CRUD formats.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$table = self::table();
		$token = hash( 'sha256', random_bytes( 32 ) );
		// Reserved entry 0 is a lease, not a real memory ID. All ownership changes are writes,
		// avoiding connection-scoped advisory locks on reconnecting/read-replica WP hosts.
		$wpdb->query( "INSERT IGNORE INTO `{$table}` (entry_id,content_hash,attempts,next_attempt,last_error)
			VALUES (0,'',0,0,'worker lease')" );
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET content_hash=%s, next_attempt=%d
			WHERE entry_id=0 AND next_attempt <= %d", $token, time() + 120, time() ) );
		if ( $claimed !== 1 ) {
			return false;
		}
		self::$lock_token = $token;
		return true;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function renew(): bool {
		// Custom-table leases/coverage must use uncached database reads and writes. Identifiers are core-validated wpdb prefix plus fixed suffixes; SQL expressions are fixed and all variable values use prepare/CRUD formats.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$table = self::table();
		return $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET next_attempt=GREATEST(next_attempt+1,%d)
			WHERE entry_id=0 AND content_hash=%s AND next_attempt > %d", time() + 120, self::$lock_token, time() ) ) === 1;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function release(): void {
		// Custom-table leases/coverage must use uncached database reads and writes. Identifiers are core-validated wpdb prefix plus fixed suffixes; SQL expressions are fixed and all variable values use prepare/CRUD formats.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE entry_id=0 AND content_hash=%s", self::$lock_token ) );
		self::$lock_token = null;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function state(): array {
		return (array) get_option( self::STATE, array() );
	}

	private static function save( array $state ): void {
		update_option( self::STATE, $state, false );
	}

	/** Coalesce new writes into the shared worker without resetting retry/auth state. */
	public static function wake(): void {
		$state = self::state();
		if ( ( $state['phase'] ?? '' ) !== 'paused_auth' ) {
			self::schedule( max( time(), (int) ( $state['cooldown_until'] ?? 0 ) ), $state );
		}
	}

	private static function fingerprint_sql(): string {
		return "SHA2(CONCAT(m.memory_key, CHAR(0), m.value), 256)";
	}

	/** Counts are current coverage, not an inferred completion percentage. Admin-only at API boundary. */
	public static function status(): array {
		// Custom-table leases/coverage must use uncached database reads and writes. Identifiers are core-validated wpdb prefix plus fixed suffixes; SQL expressions are fixed and all variable values use prepare/CRUD formats.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$memory = Botcreds_Memory_DB::table_name();
		$jobs = self::table();
		$hash = self::fingerprint_sql();
		$coverage = $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(embedding IS NOT NULL) AS embedded FROM `{$memory}`", ARRAY_A );
		$failed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$memory}` m JOIN `{$jobs}` j ON j.entry_id=m.id
			WHERE m.embedding IS NULL AND j.content_hash={$hash} AND j.attempts >= 3" );
		$queue_error = ! empty( $wpdb->last_error );
		$total = (int) ( $coverage['total'] ?? 0 );
		$embedded = (int) ( $coverage['embedded'] ?? 0 );
		$state = self::state();
		$running = (int) $wpdb->get_var( "SELECT next_attempt FROM `{$jobs}` WHERE entry_id=0" ) > time();
		if ( $queue_error ) {
			$state['phase'] = 'storage_failed';
			$state['last_error'] = 'Could not read embedding queue; check its migration and database availability.';
		} elseif ( ! $running && ( $state['phase'] ?? '' ) === 'running' ) {
			$state['phase'] = 'interrupted';
		}
		return array_merge( array( 'phase' => 'idle', 'last_error' => '', 'last_activity' => 0, 'attempts' => 0 ), $state,
			array( 'total' => $total, 'embedded' => $embedded, 'pending' => $total - $embedded, 'failed' => $failed,
				'running' => $running, 'next_scheduled' => wp_next_scheduled( self::HOOK ), 'max_attempts' => self::MAX_ATTEMPTS,
				'total_attempts' => (int) ( $state['attempts'] ?? 0 ), 'max_attempts_per_entry' => self::MAX_ATTEMPTS,
				'attempts_scope' => 'attempts/total_attempts are cumulative worker requests; max_attempts/max_attempts_per_entry apply per entry content version.' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** A retry is explicit; ordinary Start never erases exhausted-attempt evidence. */
	public static function start( bool $retry_failed = false ): array {
		// Custom-table leases/coverage must use uncached database reads and writes. Identifiers are core-validated wpdb prefix plus fixed suffixes; SQL expressions are fixed and all variable values use prepare/CRUD formats.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		if ( ! self::acquire() ) {
			return array( 'busy' => true, 'message' => 'Worker busy or queue storage unavailable.' );
		}
		try {
			if ( $retry_failed ) {
				$table = self::table();
				if ( $wpdb->query( "DELETE FROM `{$table}` WHERE attempts >= 3" ) === false ) {
					return array( 'error' => 'Could not reset failed jobs.' );
				}
			}
			$state = self::state();
			$state['phase'] = 'queued';
			$state['cooldown_until'] = 0;
			$state['last_error'] = '';
			self::save( $state );
			delete_option( 'botcreds_memory_backfill_cursor' );
			self::schedule( time(), $state );
		} finally {
			self::release();
		}
		return self::status();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function schedule( int $when, array $state ): void {
		$scheduled = wp_next_scheduled( self::HOOK );
		if ( $scheduled && (int) $scheduled <= $when ) {
			return;
		}
		if ( $scheduled ) {
			wp_unschedule_event( $scheduled, self::HOOK );
		}
		$result = wp_schedule_single_event( $when, self::HOOK, array(), true );
		if ( is_wp_error( $result ) || $result === false ) {
			$state['phase'] = 'schedule_failed';
			$state['last_error'] = 'Background scheduling failed. Use Run batch now or WP-CLI.';
			self::save( $state );
		}
	}

	/** At most two API calls (10s each), including when executed through admin/CLI. */
	public static function run( ?int $only_entry = null ): array {
		// Custom-table leases/coverage must use uncached database reads and writes. Identifiers are core-validated wpdb prefix plus fixed suffixes; SQL expressions are fixed and all variable values use prepare/CRUD formats.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		if ( ! self::acquire() ) {
			// A per-entry cron event must not disappear just because another worker owns the lock.
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_single_event( time() + 60, self::HOOK );
			}
			return array( 'busy' => true, 'message' => 'Worker busy or queue storage unavailable.' );
		}
		try {
			$state = self::state();
			if ( ! Botcreds_Memory_Embeddings::is_enabled() ) {
				$state['phase'] = 'paused';
				$state['last_error'] = 'Configure an embedding API key, then Start backfill.';
				self::save( $state );
				return array( 'paused' => true );
			}
			if ( ( $state['phase'] ?? '' ) === 'paused_auth' ) {
				return array( 'paused' => true );
			}
			if ( (int) ( $state['cooldown_until'] ?? 0 ) > time() ) {
				self::schedule( (int) $state['cooldown_until'], $state );
				return array( 'waiting' => true );
			}
			$state['phase'] = 'waiting';
			$memory = Botcreds_Memory_DB::table_name();
			$jobs = self::table();
			$hash = self::fingerprint_sql();
			// Remove retry metadata for deleted entries; retain no deleted content in this queue.
			if ( $wpdb->query( "DELETE j FROM `{$jobs}` j LEFT JOIN `{$memory}` m ON m.id=j.entry_id WHERE m.id IS NULL AND j.entry_id <> 0" ) === false ) {
				$state['phase'] = 'storage_failed';
				$state['last_error'] = 'Could not maintain embedding queue; check its migration and database availability.';
				self::save( $state );
				return array( 'error' => 'Queue maintenance failed.' );
			}
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT m.*, COALESCE(j.attempts,0) AS job_attempts, j.content_hash AS job_hash FROM `{$memory}` m
				LEFT JOIN `{$jobs}` j ON m.id=j.entry_id WHERE m.embedding IS NULL AND (%d=1 OR m.id=%d)
				AND (j.entry_id IS NULL OR j.content_hash <> {$hash} OR (j.attempts < 3 AND j.next_attempt <= %d))
				ORDER BY m.id ASC LIMIT 2", $only_entry === null ? 1 : 0, $only_entry ?? 0, time()
			), ARRAY_A );
			if ( $wpdb->last_error ) {
				$state['phase'] = 'storage_failed';
				$state['last_error'] = 'Could not read embedding queue; check its migration and database availability.';
				self::save( $state );
				return array( 'error' => 'Queue read failed.' );
			}
			$deadline = microtime( true ) + 22;
			foreach ( $rows ?: array() as $row ) {
				if ( microtime( true ) + 10 > $deadline ) {
					break;
				}
				if ( ! self::renew() ) {
					return array( 'error' => 'Worker lease lost; batch stopped.' );
				}
				$fingerprint = hash( 'sha256', $row['memory_key'] . "\0" . $row['value'] );
				$attempt = $row['job_hash'] === $fingerprint ? (int) $row['job_attempts'] + 1 : 1;
				$next = time() + min( 3600, 60 * ( 2 ** ( $attempt - 1 ) ) ) + wp_rand( 0, 15 );
				// Persist the attempt BEFORE network I/O so an interrupted worker is recoverable.
				$result = $wpdb->replace( $jobs, array( 'entry_id' => $row['id'], 'content_hash' => $fingerprint,
					'attempts' => $attempt, 'next_attempt' => $next, 'last_error' => 'Attempt interrupted or pending.' ), array( '%d', '%s', '%d', '%d', '%s' ) );
				if ( $result === false ) {
					$state['phase'] = 'storage_failed';
					$state['last_error'] = 'Could not persist embedding attempt; no API request was sent.';
					break;
				}
				$state['last_activity'] = time();
				$state['attempts'] = (int) ( $state['attempts'] ?? 0 ) + 1;
				$state['phase'] = 'running';
				self::save( $state );
				// Schedule recovery before I/O: abrupt process death cannot reach the final reschedule.
				self::schedule( $next, $state );
				$vector = Botcreds_Memory_Embeddings::embed( $row['memory_key'] . ' ' . $row['value'] );
				$error = Botcreds_Memory_Embeddings::last_error();
				if ( ! self::renew() ) {
					return array( 'error' => 'Worker lease lost; result was not written.' );
				}
				if ( $vector ) {
					// A concurrent edit must not receive a vector for its old contents.
					$written = $wpdb->query( $wpdb->prepare( "UPDATE `{$memory}` SET embedding=%s WHERE id=%d
						AND BINARY memory_key=BINARY %s AND BINARY value=BINARY %s AND embedding IS NULL",
						wp_json_encode( $vector ), $row['id'], $row['memory_key'], $row['value'] ) );
					if ( $written !== false ) {
						$wpdb->delete( $jobs, array( 'entry_id' => $row['id'], 'content_hash' => $fingerprint ), array( '%d', '%s' ) );
						continue;
					}
					$error = array( 'message' => 'Could not store embedding; retry pending.', 'retryable' => true, 'code' => 0 );
				}
				$error = $error ?: array( 'message' => 'Embedding response invalid.', 'retryable' => false, 'code' => 0 );
				$attempt = ! $error['retryable'] ? self::MAX_ATTEMPTS : $attempt;
				$wpdb->update( $jobs, array( 'attempts' => $attempt, 'last_error' => $error['message'] ), array( 'entry_id' => $row['id'] ) );
				$state['last_error'] = $error['message'];
				if ( in_array( $error['code'], array( 401, 403 ), true ) ) {
					$state['phase'] = 'paused_auth';
					break;
				}
				if ( $error['code'] === 429 || $error['retryable'] ) {
					$state['cooldown_until'] = $next;
					break;
				}
			}
			if ( ! in_array( $state['phase'] ?? '', array( 'paused_auth', 'storage_failed' ), true ) ) {
				$state['phase'] = 'waiting';
			}
			self::save( $state );
			$status = self::status();
			if ( ( $state['phase'] ?? '' ) === 'paused_auth' ) {
				// Keep the global authentication pause even if this was the last eligible row.
			} elseif ( $status['pending'] === 0 ) {
				$state['phase'] = 'complete';
				$state['last_error'] = '';
				self::save( $state );
			} elseif ( $status['pending'] === $status['failed'] ) {
				$state['phase'] = 'needs_attention';
				self::save( $state );
			} elseif ( ! in_array( $state['phase'], array( 'paused_auth', 'storage_failed' ), true ) ) {
				self::schedule( max( time() + 60, (int) ( $state['cooldown_until'] ?? 0 ) ), $state );
			}
		} finally {
			self::release();
		}
		return self::status();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/embeddings/backfill', array(
			array( 'methods' => 'GET', 'callback' => function () { return new WP_REST_Response( self::status() ); },
				'permission_callback' => array( __CLASS__, 'can_manage' ) ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'handle_action' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args' => array( 'action' => array( 'type' => 'string', 'enum' => array( 'start', 'run', 'retry' ), 'required' => true ) ) )
		) );
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function handle_action( WP_REST_Request $request ): WP_REST_Response {
		$action = $request->get_param( 'action' );
		if ( ! in_array( $action, array( 'start', 'run', 'retry' ), true ) ) {
			return new WP_REST_Response( array( 'error' => 'Invalid action.' ), 400 );
		}
		$result = $action === 'run' ? self::run() : self::start( $action === 'retry' );
		return new WP_REST_Response( $result, ! empty( $result['busy'] ) ? 409 : ( ! empty( $result['error'] ) ? 500 : 200 ) );
	}
}
