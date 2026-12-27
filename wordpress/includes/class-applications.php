<?php
/** Deliberate application of accepted proposals to managed, shared-store memory. No Skill execution. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Botcreds_Memory_Applications {
	const PREFIX = 'derived-memory/';
	public static function managed_key( string $key ): bool { return strncasecmp( $key, self::PREFIX, strlen( self::PREFIX ) ) === 0; }
	public static function protected_key( string $key ): bool {
		if ( self::managed_key( $key ) ) { return true; }
		$existing = Botcreds_Memory_DB::get_by_key( $key, true );
		return $existing && self::managed_key( $existing['key'] );
	}
	public static function key( string $scope, string $topic ): string { return self::PREFIX . hash( 'sha256', $scope ) . '/' . hash( 'sha256', $topic ); }
	private static function identity( string $scope, string $proposal ): string { return hash( 'sha256', Botcreds_Memory_Proposals::identity( $scope, $proposal ) . "\0apply" ); }
	private static function error( string $code, string $message, int $status = 409 ) { return new WP_Error( $code, $message, array( 'status' => $status ) ); }
	public static function permission( WP_REST_Request $request ) {
		return current_user_can( 'manage_options' ) ? Botcreds_Memory_Archive::permission( $request ) : self::error( 'application_admin_required', 'An enrolled administrator must authorize publication to the shared memory store.', 403 );
	}
	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/proposals/(?P<proposal_id>[A-Za-z0-9_.:-]+)/apply', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'apply' ), 'permission_callback' => array( __CLASS__, 'permission' ) ) );
	}
	// Fixed plugin tables and uncached reads under the scope transaction are required for application/deletion consistency.
	// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	public static function receipt( string $scope, string $proposal ) {
		global $wpdb; $table = Botcreds_Memory_Proposals::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE identity_hash=%s AND BINARY scope=BINARY %s", self::identity( $scope, $proposal ), $scope ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'application lookup failed' ); }
		if ( ! $row ) { return null; }
		$record = json_decode( $row['payload'], true );
		if ( $row['record_type'] !== 'apply' || ! hash_equals( $row['payload_hash'], hash( 'sha256', $row['payload'] ) ) || ! is_array( $record )
			|| array_keys( $record ) !== array( 'memory_key', 'value_hash', 'entry_id', 'replaces' ) || ! self::managed_key( $record['memory_key'] )
			|| ! is_string( $record['value_hash'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $record['value_hash'] ) || ! is_int( $record['entry_id'] ) || $record['entry_id'] < 1
			|| ! is_string( $record['replaces'] ) || ( '' !== $record['replaces'] && ! Botcreds_Memory_Proposals::identifier( $record['replaces'] ) )
			|| $row['parent_hash'] !== Botcreds_Memory_Proposals::identity( $scope, $proposal ) || (int) $row['revision'] !== 0 ) { throw new RuntimeException( 'application receipt unverified' ); }
		return $record;
	}
	public static function apply( WP_REST_Request $request ) {
		$permission = self::permission( $request ); if ( is_wp_error( $permission ) ) { return $permission; }
		if ( true !== $request->get_param( 'shared_store_authorized' ) ) { return self::error( 'application_consent_required', 'Confirm publication into the curated store. Existing memory grants and source-scope visibility/taxonomy policy control readers; archive enrollment is separate.', 400 ); }
		$expected = $request->get_param( 'expected_review_revision' ); $replaces = $request->get_param( 'replaces' );
		if ( ! is_int( $expected ) || $expected < 1 || ! is_string( $replaces ) || ( '' !== $replaces && ! Botcreds_Memory_Proposals::identifier( $replaces ) ) ) { return self::error( 'application_invalid', 'Supply the accepted review revision and an explicit replaces proposal ID, or empty string for a new topic.', 400 ); }
		$result = Botcreds_Memory_Sync::write( $request, function () use ( $request, $expected, $replaces ) {
			global $wpdb;
			foreach ( array( Botcreds_Memory_DB::table_name(), Botcreds_Memory_DB::revisions_table_name(), Botcreds_Memory_DB::relationships_table_name() ) as $table ) {
				$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
				if ( ! is_string( $engine ) || strtolower( $engine ) !== 'innodb' ) { return self::error( 'application_engine_required', 'Managed memory requires transactional curated tables.', 503 ); }
			}
			$detail = Botcreds_Memory_Proposals::retrieve( $request ); if ( is_wp_error( $detail ) ) { return $detail; } $detail = $detail->get_data();
			if ( $detail['status'] !== 'accepted' || $detail['review_revision'] !== $expected ) { return self::error( 'application_review_conflict', 'Retrieve and approve the current proposal before applying.' ); }
			$scope = $request->get_param( 'scope' ); $record = $detail['record']; $id = $record['proposal_id'];
			if ( 'skill' === $record['kind'] ) { return self::error( 'application_skill_not_supported', 'Skill proposals remain inspectable file suggestions; applying or executing generated Skill files is not supported.', 400 ); }
			$key = self::key( $scope, $record['topic'] ); $table = Botcreds_Memory_DB::table_name();
			$current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE memory_key=%s FOR UPDATE", $key ), ARRAY_A );
			if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'memory lookup failed' ); }
			$prior = self::receipt( $scope, $id );
			if ( $prior ) {
				if ( $prior['replaces'] !== $replaces ) { return self::error( 'application_replay_conflict', 'Application already exists with a different replacement selection.' ); }
				return new WP_REST_Response( array( 'application' => $prior, 'current' => $current && hash_equals( $prior['value_hash'], hash( 'sha256', $current['value'] ) ), 'replayed' => true, 'canonical_memory_written' => false, 'skill_installed' => false ), 200 );
			}
			if ( $current ) {
				$previous = '' !== $replaces ? self::receipt( $scope, $replaces ) : null;
				if ( ! $previous || $previous['memory_key'] !== $key || (int) $current['id'] !== $previous['entry_id'] || ! hash_equals( $previous['value_hash'], hash( 'sha256', $current['value'] ) ) ) { return self::error( 'application_destination_conflict', 'This topic already has current memory. Explicitly select its current applied proposal; no blind overwrite.' ); }
			} elseif ( '' !== $replaces ) { return self::error( 'application_destination_conflict', 'The selected replacement is no longer current.' ); }
			$value = Botcreds_Memory_Archive::encode( array( 'kind' => $record['kind'], 'statement' => $record['statement'], 'scope' => $scope, 'topic' => $record['topic'], 'proposal_id' => $id, 'producer' => $record['producer'] ) );
			$fields = array( 'value' => $value, 'namespace' => self::PREFIX . hash( 'sha256', $scope ), 'tags' => 'reviewed-proposal,' . $record['kind'], 'author' => 'reviewed-proposal', 'embedding' => null, 'expires_at' => null );
			if ( $current ) { $written = $wpdb->update( $table, $fields, array( 'id' => $current['id'] ) ); $entry_id = (int) $current['id']; }
			else { $fields['memory_key'] = $key; $written = $wpdb->insert( $table, $fields ); $entry_id = (int) $wpdb->insert_id; }
			if ( false === $written || $entry_id < 1 ) { throw new RuntimeException( 'memory write failed' ); }
			if ( false === $wpdb->insert( Botcreds_Memory_DB::revisions_table_name(), array( 'entry_id' => $entry_id, 'content' => $value, 'author_id' => get_current_user_id(), 'author_name' => 'reviewed-proposal' ) ) ) { throw new RuntimeException( 'revision write failed' ); }
			$receipt = array( 'memory_key' => $key, 'value_hash' => hash( 'sha256', $value ), 'entry_id' => $entry_id, 'replaces' => $replaces );
			$payload = Botcreds_Memory_Archive::encode( $receipt ); $ledger = Botcreds_Memory_Proposals::table();
			if ( false === $wpdb->insert( $ledger, array( 'identity_hash' => self::identity( $scope, $id ), 'scope' => $scope, 'record_type' => 'apply', 'parent_hash' => Botcreds_Memory_Proposals::identity( $scope, $id ), 'revision' => 0,
				'topic_hash' => '', 'payload_hash' => hash( 'sha256', $payload ), 'payload' => $payload, 'uploader_id' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ) ) ) ) { throw new RuntimeException( 'application receipt write failed' ); }
			Botcreds_Memory_Sync::changed( $scope, 'proposal', Botcreds_Memory_Proposals::identity( $scope, $id ) );
			return new WP_REST_Response( array( 'application' => $receipt, 'current' => true, 'replayed' => false, 'canonical_memory_written' => true, 'skill_installed' => false, 'source_deletion' => 'managed_current_memory_and_matching_revisions_are_purged' ), 200 );
		} );
		if ( ! is_wp_error( $result ) && ! $result->get_data()['replayed'] ) { Botcreds_Memory_Embeddings::schedule_embed( $result->get_data()['application']['entry_id'] ); }
		return $result;
	}
	/** Called before proposal deletion in the same scope transaction. Never resurrects replaced memory. */
	public static function purge( string $scope, string $proposal ): void {
		global $wpdb; $receipt = self::receipt( $scope, $proposal ); if ( ! $receipt ) { return; }
		$table = Botcreds_Memory_DB::table_name(); $revisions = Botcreds_Memory_DB::revisions_table_name();
		$current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE memory_key=%s FOR UPDATE", $receipt['memory_key'] ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'managed purge lookup failed' ); }
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `{$revisions}` WHERE entry_id=%d AND SHA2(content,256)=%s", $receipt['entry_id'], $receipt['value_hash'] ) ) ) { throw new RuntimeException( 'managed revision purge failed' ); }
		if ( $current && hash_equals( $receipt['value_hash'], hash( 'sha256', $current['value'] ) ) ) {
			// The key is managed-only. Delete relations/revisions too, without embedding jobs or partial CRUD side effects.
			$relations = Botcreds_Memory_DB::relationships_table_name();
			foreach ( array( $wpdb->prepare( "DELETE FROM `{$relations}` WHERE source_id=%d OR target_id=%d", $current['id'], $current['id'] ),
				$wpdb->prepare( "DELETE FROM `{$revisions}` WHERE entry_id=%d", $current['id'] ), $wpdb->prepare( "DELETE FROM `{$table}` WHERE id=%d", $current['id'] ) ) as $sql ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every statement in this fixed array is prepared above; no caller SQL.
				if ( false === $wpdb->query( $sql ) ) { throw new RuntimeException( 'managed memory purge failed' ); }
			}
		}
	}
	public static function purge_scope( string $scope ): void {
		global $wpdb; $table = Botcreds_Memory_Proposals::table(); $after = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE BINARY scope=BINARY %s AND record_type='proposal' AND id>%d ORDER BY id ASC LIMIT 100", $scope, $after ), ARRAY_A );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'managed scope purge failed' ); }
			foreach ( $rows as $row ) { $record = json_decode( $row['payload'], true ); if ( ! is_array( $record ) || ! isset( $record['proposal_id'] ) || ! hash_equals( $row['payload_hash'], hash( 'sha256', $row['payload'] ) ) ) { throw new RuntimeException( 'purge proposal unverified' ); } self::purge( $scope, $record['proposal_id'] ); $after = (int) $row['id']; }
		} while ( count( $rows ) === 100 );
	}
	// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}
