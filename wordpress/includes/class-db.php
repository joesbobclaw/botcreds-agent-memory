<?php
/**
 * Database schema and CRUD operations for BotCreds Agent Memory.
 *
 * @package BotCreds_Agent_Memory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles database table creation and all CRUD operations.
 */
class Botcreds_Memory_DB {

	/**
	 * Get the full table name including the WP prefix.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory';
	}

	/**
	 * Create or upgrade the custom table.
	 * Called on plugin activation.
	 */
	public static function create_table(): void {
		global $wpdb;

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			memory_key  VARCHAR(255)    NOT NULL,
			namespace   VARCHAR(255)    NULL DEFAULT NULL,
			value       LONGTEXT        NOT NULL,
			tags        TEXT            NULL,
			author      VARCHAR(100)    NULL DEFAULT '',
			expires_at  DATETIME        NULL DEFAULT NULL,
			embedding   LONGTEXT        NULL DEFAULT NULL COMMENT 'JSON float array from OpenAI',
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY memory_key (memory_key),
			KEY author (author),
			KEY expires_at (expires_at),
			KEY namespace (namespace),
			KEY tag_csv (tags(100))
		) ENGINE=InnoDB {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'botcreds_memory_db_version', BOTCREDS_MEMORY_VERSION );

		// Create relationships table.
		$rel_table = self::relationships_table_name();
		$rel_sql   = "CREATE TABLE {$rel_table} (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			source_id   BIGINT UNSIGNED NOT NULL,
			target_id   BIGINT UNSIGNED NOT NULL,
			rel_type    VARCHAR(50)     NOT NULL DEFAULT 'references',
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY rel_unique (source_id, target_id, rel_type),
			KEY target (target_id),
			KEY rel_type (rel_type)
		) ENGINE=InnoDB {$charset};";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		dbDelta( $rel_sql );

		// Create revisions table.
		$rev_table = self::revisions_table_name();
		$rev_sql   = "CREATE TABLE {$rev_table} (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			entry_id    BIGINT UNSIGNED NOT NULL,
			content     LONGTEXT        NOT NULL,
			author_id   BIGINT UNSIGNED NULL DEFAULT NULL,
			author_name VARCHAR(200)   NULL DEFAULT NULL,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY entry_id (entry_id),
			KEY author_id (author_id)
		) ENGINE=InnoDB {$charset};";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		dbDelta( $rev_sql );
	}

	/**
	 * Get the relationships table name including WP prefix.
	 *
	 * @return string
	 */
	public static function relationships_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory_relationships';
	}

	/**
	 * Get the revisions table name including WP prefix.
	 *
	 * @return string
	 */
	public static function revisions_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'botcreds_memory_revisions';
	}

	/** Internal metadata lookup: no value or embedding is fetched before authorization. */
	public static function entry_metadata( string $key ): ?array {
		global $wpdb; $table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id,memory_key AS `key`,namespace,tags FROM `{$table}` WHERE memory_key=%s", $key ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** Apply account/policy restrictions before pagination/counts, fetching metadata only. */
	private static function policy_predicate( array &$values ): string {
		if ( ! class_exists( 'Botcreds_Memory_Agent_Scope', false ) || current_user_can( 'manage_options' ) ) { return '1=1'; }
		global $wpdb; $table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( "SELECT id,memory_key AS `key`,namespace,tags FROM `{$table}`", ARRAY_A );
		$ids = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) { if ( Botcreds_Memory_Access_Control::can_access_entry( $row ) ) { $ids[] = (int) $row['id']; } }
		if ( ! $ids ) { return '1=0'; }
		$values = array_merge( $values, $ids );
		return 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
	}

	/**
	 * Get a single entry by exact key.
	 *
	 * @param string $key             The memory key.
	 * @param bool   $include_expired Whether to include expired entries.
	 * @return array|null Row as associative array or null.
	 */
	public static function get_by_key( string $key, bool $include_expired = false ): ?array {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) { return null; }
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare( "SELECT * FROM `{$table}` WHERE memory_key = %s", $key );

		if ( ! $include_expired ) {
			$sql .= ' AND (expires_at IS NULL OR expires_at > NOW())';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $sql, ARRAY_A );
		$entry = $row ? self::format_row( $row ) : null;
		return $entry && ( ! class_exists( 'Botcreds_Memory_Agent_Scope', false ) || Botcreds_Memory_Access_Control::can_access_entry( $entry ) ) ? $entry : null;
	}

	/**
	 * Get a single entry by ID.
	 *
	 * @param int $id The entry ID.
	 * @return array|null Row as associative array or null.
	 */
	public static function get_by_id( int $id ): ?array {
		global $wpdb;
		$table = self::table_name();
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$metadata = $wpdb->get_row( $wpdb->prepare( "SELECT id,memory_key AS `key`,namespace,tags FROM `{$table}` WHERE id=%d", $id ), ARRAY_A );
			if ( ! is_array( $metadata ) || ! Botcreds_Memory_Access_Control::can_access_entry( $metadata ) ) { return null; }
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$prepared = $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $prepared, ARRAY_A );

		$entry = $row ? self::format_row( $row ) : null;
		return $entry && ( ! class_exists( 'Botcreds_Memory_Agent_Scope', false ) || Botcreds_Memory_Access_Control::can_access_entry( $entry ) ) ? $entry : null;
	}

	/**
	 * List entries with optional filtering.
	 *
	 * @param array $args {
	 *     Optional arguments.
	 *     @type string $key_prefix      Key prefix filter.
	 *     @type array  $tags            Tags to filter by.
	 *     @type string $search          Text search term (LIKE on value).
	 *     @type int    $limit           Max results (default 20, max 100).
	 *     @type int    $offset          Pagination offset.
	 *     @type bool   $include_expired Include expired entries.
	 * }
	 * @return array { entries: array[], total: int }
	 */
	public static function list_entries( array $args = array() ): array {
		global $wpdb;
		$table = self::table_name();

		$defaults = array(
			'key_prefix'      => '',
			'namespace'       => '',
			'tags'            => array(),
			'search'          => '',
			'limit'           => 20,
			'offset'          => 0,
			'include_expired' => false,
		);
		$args = wp_parse_args( $args, $defaults );

		// Clamp limit.
		$args['limit'] = max( 1, min( 100, (int) $args['limit'] ) );
		$args['offset'] = max( 0, (int) $args['offset'] );

		$where  = array();
		$values = array();
		$where[] = self::policy_predicate( $values );

		// Expiry filter.
		if ( ! $args['include_expired'] ) {
			$where[] = '(expires_at IS NULL OR expires_at > NOW())';
		}

		// Key prefix filter.
		if ( ! empty( $args['key_prefix'] ) ) {
			$where[] = 'memory_key LIKE %s';
			$values[] = $wpdb->esc_like( $args['key_prefix'] ) . '%';
		}

		// Namespace filter — exact match OR descendent prefix match.
		if ( ! empty( $args['namespace'] ) ) {
			$ns       = sanitize_text_field( $args['namespace'] );
			$where[]  = '(namespace = %s OR namespace LIKE %s)';
			$values[] = $ns;
			$values[] = $wpdb->esc_like( $ns ) . '/%';
		}

		// Tag filter — match all provided tags.
		if ( ! empty( $args['tags'] ) ) {
			foreach ( (array) $args['tags'] as $tag ) {
				$tag = sanitize_text_field( $tag );
				// Match comma-separated tags: tag at start, end, middle, or alone.
				$where[] = "(tags LIKE %s OR tags LIKE %s OR tags LIKE %s OR tags = %s)";
				$escaped  = $wpdb->esc_like( $tag );
				$values[] = $escaped . ',%';
				$values[] = '%,' . $escaped . ',%';
				$values[] = '%,' . $escaped;
				$values[] = $tag;
			}
		}

		// Text search (LIKE on value and key).
		if ( ! empty( $args['search'] ) ) {
			$where[] = '(value LIKE %s OR memory_key LIKE %s)';
			$escaped  = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$values[] = $escaped;
			$values[] = $escaped;
		}

		$where_sql = '';
		if ( ! empty( $where ) ) {
			$where_sql = 'WHERE ' . implode( ' AND ', $where );
		}

		// Count total.
		$count_sql = "SELECT COUNT(*) FROM `{$table}` {$where_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count_sql = $wpdb->prepare( $count_sql, ...$values );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var( $count_sql );

		// Fetch rows.
		$order = ! empty( $args['order_key'] ) ? 'memory_key ASC,id ASC' : 'updated_at DESC,id DESC';
		$query = "SELECT * FROM `{$table}` {$where_sql} ORDER BY {$order} LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$query_values = array_merge( $values, array( $args['limit'], $args['offset'] ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$prepared_query = $wpdb->prepare( $query, ...$query_values );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $prepared_query, ARRAY_A );

		// Derive completeness from the same result set, not the separate COUNT
		// query. A full page, error, or post-query policy rejection is ambiguous.
		$read_ok = is_array( $rows ) && empty( $wpdb->last_error );
		$entries = array_map( array( __CLASS__, 'format_row' ), $rows ?: array() );
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) ) { $entries = Botcreds_Memory_Access_Control::filter_entries( $entries ); }

		return array(
			'entries' => $entries,
			'total'   => $total,
			'complete' => $read_ok && 0 === $args['offset']
				&& count( $rows ) < $args['limit'] && count( $rows ) === count( $entries ),
		);
	}

	/**
	 * Upsert an entry (insert or update by key).
	 *
	 * @param array $data {
	 *     @type string      $key        Required. The memory key.
	 *     @type string      $value      Required. The value to store.
	 *     @type array       $tags       Optional. Array of tag strings.
	 *     @type string      $author     Optional. Author identifier.
	 *     @type string|null $expires_at Optional. Expiry datetime (Y-m-d H:i:s).
	 * }
	 * @return array|null The upserted row or null on failure.
	 */
	public static function upsert( array $data ): ?array {
		// No core CRUD API exists for these custom tables. Identifiers use only core-validated wpdb prefix/fixed suffixes; values use prepare or explicit CRUD formats. Fresh reads avoid stale relationship/permission data.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$table = self::table_name();

		$key   = sanitize_text_field( $data['key'] ?? '' );
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! Botcreds_Memory_Agent_Scope::can_upsert( $data ) ) { return null; }
		// Managed application keys may only be written through the reviewed proposal pipeline.
		if ( class_exists( 'Botcreds_Memory_Applications', false ) && Botcreds_Memory_Applications::managed_key( $key ) ) { return null; }
		$value = $data['value'] ?? '';

		if ( empty( $key ) || $value === '' ) {
			return null;
		}

		$existing = self::get_by_key( $key, true );
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) { return null; }
		// Match the stored key too: database collations may equate accented/case variants.
		if ( $existing && class_exists( 'Botcreds_Memory_Applications', false ) && Botcreds_Memory_Applications::managed_key( $existing['key'] ) ) { return null; }
		$user = wp_get_current_user();
		$default_author = $existing['author'] ?? '';
		if ( $default_author === '' ) {
			$default_author = $user->user_login ?? '';
		}
		$tags = isset( $data['tags'] )
			? implode( ',', array_map( 'sanitize_text_field', (array) $data['tags'] ) )
			: implode( ',', $existing['tags'] ?? array() );
		$author = sanitize_text_field( $data['author'] ?? $default_author );
		$expires_at = array_key_exists( 'expires_at', $data )
			? ( ! empty( $data['expires_at'] ) ? sanitize_text_field( $data['expires_at'] ) : null )
			: ( $existing['expires_at'] ?? null );
		$namespace = strpos( $key, '/' ) !== false
			? implode( '/', array_slice( explode( '/', $key ), 0, -1 ) ) : null;
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! Botcreds_Memory_Access_Control::can_access_entry( array( 'key' => $existing['key'] ?? $key, 'namespace' => $namespace, 'tags' => '' === $tags ? array() : explode( ',', $tags ) ) ) ) { return null; }

		$fields = array( 'value' => $value, 'tags' => $tags, 'author' => $author,
			'namespace' => $namespace, 'expires_at' => $expires_at );
		$conditional = array_key_exists( 'expected_value_hash', $data );
		if ( $conditional ) {
			$expected = $data['expected_value_hash'];
			if ( $existing ) {
				if ( $existing['key'] !== $key || ! is_string( $expected ) || ! hash_equals( hash( 'sha256', $existing['value'] ), $expected ) ) {
					return null;
				}
				if ( $existing['value'] === $value ) { return $existing; }
				// The comparison and mutation are in one statement, including exact-key identity.
				$result = $wpdb->query( $wpdb->prepare(
					"UPDATE `{$table}` SET value=%s, embedding=NULL WHERE id=%d AND BINARY memory_key=BINARY %s AND SHA2(value,256)=%s",
					$value, $existing['id'], $key, $expected
				) );
				if ( 1 !== $result ) { return null; }
				self::record_revision( $existing['id'], $value );
				return self::get_by_id( $existing['id'] );
			}
			if ( null !== $expected ) { return null; }
			// The unique memory_key index makes simultaneous creates fail, not overwrite.
		}

		if ( $existing ) {
			$content_changed = $existing['value'] !== $value;
			$unchanged = ! $content_changed && implode( ',', $existing['tags'] ) === $tags
				&& $existing['author'] === $author && $existing['namespace'] === $namespace
				&& $existing['expires_at'] === $expires_at;
			if ( $unchanged ) {
				return $existing;
			}
			if ( $content_changed ) {
				$fields['embedding'] = null;
			}
			$result = $wpdb->update( $table, $fields, array( 'id' => $existing['id'] ) );
			if ( $result === false ) {
				return null;
			}
			if ( $content_changed ) {
				self::record_revision( $existing['id'], $value );
			}
			return self::get_by_id( $existing['id'] );
		}

		$fields['memory_key'] = $key;
		$result = $wpdb->insert( $table, $fields );
		if ( $result === false || ! $wpdb->insert_id ) {
			return null;
		}
		// Every insert changes wpdb::insert_id, including record_revision().
		$entry_id = (int) $wpdb->insert_id;
		self::record_revision( $entry_id, $value );
		return self::get_by_id( $entry_id );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Record a revision snapshot for an entry.
	 *
	 * @param int    $entry_id The entry ID.
	 * @param string $content  The content at the time of this revision.
	 */
	public static function record_revision( int $entry_id, string $content ): void {
		global $wpdb;
		$rev_table = self::revisions_table_name();

		$user        = wp_get_current_user();
		$author_id   = ! empty( $user->ID ) ? (int) $user->ID : null;
		$author_name = ! empty( $user->display_name ) ? $user->display_name : ( ! empty( $user->user_login ) ? $user->user_login : null );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$rev_table,
			array(
				'entry_id'    => $entry_id,
				'content'     => $content,
				'author_id'   => $author_id,
				'author_name' => $author_name,
			),
			array( '%d', '%s', $author_id !== null ? '%d' : null, $author_name !== null ? '%s' : null )
		);
	}

	/**
	 * Get revision history for an entry.
	 *
	 * @param int $entry_id The entry ID.
	 * @param int $limit    Max revisions to return (default 50).
	 * @return array Revisions in DESC order (newest first) with diff_from_previous.
	 */
	public static function get_revisions( int $entry_id, int $limit = 50 ): array {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! self::get_by_id( $entry_id ) ) { return array(); }
		global $wpdb;
		$rev_table = self::revisions_table_name();

		// Fetch all revisions in ASC order for diff computation.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare( "SELECT * FROM `{$rev_table}` WHERE entry_id = %d ORDER BY created_at ASC", $entry_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( ! $rows ) {
			return array();
		}

		// Compute diff_from_previous for each revision.
		$formatted  = array();
		$prev_lines = null;
		foreach ( $rows as $row ) {
			$curr_lines   = explode( "\n", $row['content'] );
			$diff_summary = null;

			if ( $prev_lines !== null ) {
				$added   = count( array_diff( $curr_lines, $prev_lines ) );
				$removed = count( array_diff( $prev_lines, $curr_lines ) );
				$parts   = array();
				if ( $added > 0 ) {
					$parts[] = '+' . $added . ' ' . ( 1 === $added ? 'line' : 'lines' );
				}
				if ( $removed > 0 ) {
					$parts[] = '-' . $removed . ' ' . ( 1 === $removed ? 'line' : 'lines' );
				}
				$diff_summary = ! empty( $parts ) ? implode( ', ', $parts ) : 'no change';
			}

			$formatted[] = array(
				'id'                 => (int) $row['id'],
				'entry_id'           => (int) $row['entry_id'],
				'content'            => $row['content'],
				'author_id'          => $row['author_id'] !== null ? (int) $row['author_id'] : null,
				'author_name'        => $row['author_name'],
				'created_at'         => $row['created_at'],
				'diff_from_previous' => $diff_summary,
			);

			$prev_lines = $curr_lines;
		}

		// Return in DESC order (newest first) and apply limit.
		return array_slice( array_reverse( $formatted ), 0, $limit );
	}

	/**
	 * Delete an entry by exact key.
	 *
	 * @param string $key The memory key.
	 * @return bool True if a row was deleted.
	 */
	public static function delete_by_key( string $key ): bool {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! self::get_by_key( $key, true ) ) { return false; }
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( $table, array( 'memory_key' => $key ), array( '%s' ) );
		return $deleted > 0;
	}

	/**
	 * Update the embedding for an entry.
	 *
	 * @param int   $id        The entry ID.
	 * @param array $embedding The float array embedding.
	 * @return bool
	 */
	public static function update_embedding( int $id, array $embedding ): bool {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$table,
			array( 'embedding' => wp_json_encode( $embedding ) ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);

		return $result !== false;
	}

	/**
	 * Get entries that need embeddings (embedding IS NULL).
	 *
	 * @param int $limit  Max rows to return.
	 * @param int $cursor Start after this ID.
	 * @return array
	 */
	public static function get_entries_needing_embeddings( int $limit = 50, int $cursor = 0 ): array {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$needing_sql = "SELECT * FROM `{$table}` WHERE embedding IS NULL AND id > %d ORDER BY id ASC LIMIT %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( $needing_sql, $cursor, $limit ), ARRAY_A );

		return array_map( array( __CLASS__, 'format_row' ), $rows ?: array() );
	}

	/**
	 * Get all entries with embeddings for similarity search.
	 *
	 * @param array $args Optional filters (key_prefix, include_expired).
	 * @return array
	 */
	public static function get_entries_with_embeddings( array $args = array() ): array {
		global $wpdb;
		$table = self::table_name();

		$where  = array( 'embedding IS NOT NULL' );
		$values = array();
		$where[] = self::policy_predicate( $values );

		if ( empty( $args['include_expired'] ) ) {
			$where[] = '(expires_at IS NULL OR expires_at > NOW())';
		}

		if ( ! empty( $args['key_prefix'] ) ) {
			$where[] = 'memory_key LIKE %s';
			$values[] = $wpdb->esc_like( $args['key_prefix'] ) . '%';
		}

		if ( ! empty( $args['namespace'] ) ) {
			$ns       = sanitize_text_field( $args['namespace'] );
			$where[]  = '(namespace = %s OR namespace LIKE %s)';
			$values[] = $ns;
			$values[] = $wpdb->esc_like( $ns ) . '/%';
		}

		$where_sql = 'WHERE ' . implode( ' AND ', $where );
		$query     = "SELECT * FROM `{$table}` {$where_sql} ORDER BY updated_at DESC"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$query = $wpdb->prepare( $query, ...$values );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $query, ARRAY_A );
		$entries = array_map( array( __CLASS__, 'format_row_with_embedding' ), $rows ?: array() );
		return class_exists( 'Botcreds_Memory_Agent_Scope', false ) ? Botcreds_Memory_Access_Control::filter_entries( $entries ) : $entries;
	}

	/**
	 * Count all entries.
	 *
	 * @return int
	 */
	public static function count_entries(): int {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! current_user_can( 'manage_options' ) ) { return self::list_entries( array( 'include_expired' => true, 'limit' => 1 ) )['total']; }
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	}

	/**
	 * Count entries that have embeddings.
	 *
	 * @return int
	 */
	public static function count_embedded(): int {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! current_user_can( 'manage_options' ) ) { return count( self::get_entries_with_embeddings( array( 'include_expired' => true ) ) ); }
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE embedding IS NOT NULL" );
	}

	/**
	 * Format a database row for API output (no embedding blob).
	 *
	 * @param array $row Raw database row.
	 * @return array Formatted row.
	 */
	public static function format_row( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'key'        => $row['memory_key'],
			'namespace'  => $row['namespace'] ?? null,
			'value'      => $row['value'],
			'tags'       => ! empty( $row['tags'] ) ? explode( ',', $row['tags'] ) : array(),
			'author'     => $row['author'] ?? '',
			'expires_at' => $row['expires_at'],
			'created_at' => $row['created_at'],
			'updated_at' => $row['updated_at'],
		);
	}

	/**
	 * Format a row including the parsed embedding vector.
	 *
	 * @param array $row Raw database row.
	 * @return array Formatted row with 'embedding' as float array.
	 */
	private static function format_row_with_embedding( array $row ): array {
		$formatted = self::format_row( $row );
		$formatted['embedding'] = ! empty( $row['embedding'] ) ? json_decode( $row['embedding'], true ) : null;
		return $formatted;
	}

	/**
	 * List all namespaces with entry counts.
	 *
	 * @return array Array of { namespace: string, count: int } sorted alphabetically.
	 */
	public static function list_namespaces(): array {
		$counts = array();
		foreach ( self::visible_metadata() as $row ) {
			if ( null !== $row['namespace'] ) {
				$ns = $row['namespace'];
				$counts[ $ns ] = ( $counts[ $ns ] ?? 0 ) + 1;
			}
		}
		ksort( $counts, SORT_STRING );
		$result = array();
		foreach ( $counts as $namespace => $count ) {
			$result[] = array( 'namespace' => (string) $namespace, 'count' => $count );
		}
		return $result;
	}

	/** Scope before aggregation, using the same case-sensitive literal ACL as entry reads. */
	private static function visible_metadata(): array {
		global $wpdb;
		$table = self::table_name();
		// Unpaginated metadata only: never fetch entry values or aggregate inaccessible rows.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( "SELECT memory_key AS `key`, namespace, tags FROM `{$table}`", ARRAY_A );
		return Botcreds_Memory_Access_Control::filter_entries( $rows ?: array() );
	}

	/**
	 * List all tags with entry counts, sorted descending by count.
	 *
	 * @return array Array of { tag: string, count: int }.
	 */
	public static function list_tags(): array {
		$counts = array();
		foreach ( self::visible_metadata() as $row ) {
			$tag_str = $row['tags'] ?? '';
			$tags = array_map( 'trim', explode( ',', $tag_str ) );
			foreach ( $tags as $tag ) {
				if ( '' !== $tag ) {
					$counts[ $tag ] = ( $counts[ $tag ] ?? 0 ) + 1;
				}
			}
		}

		arsort( $counts );

		$result = array();
		foreach ( $counts as $tag => $count ) {
			$result[] = array(
				'tag'   => $tag,
				'count' => $count,
			);
		}

		return $result;
	}

	/**
	 * Fetch all memory entries with a given tag.
	 *
	 * @param string $tag   The tag to filter by.
	 * @param int    $limit Max entries to return.
	 * @return array Array of formatted entry rows.
	 */
	public static function get_by_tag( string $tag, int $limit = 100 ): array {
		$result = self::list_entries(
			array(
				'tags'  => array( sanitize_text_field( $tag ) ),
				'limit' => $limit,
			)
		);
		return $result['entries'];
	}

	/**
	 * Backfill the namespace column for existing rows whose memory_key contains '/'.
	 *
	 * Safe to call multiple times — only updates rows with namespace IS NULL.
	 */
	public static function backfill_namespaces(): void {
		global $wpdb;
		$table = self::table_name();

		$backfill_sql = "UPDATE `{$table}` SET namespace = SUBSTRING( memory_key, 1, CHAR_LENGTH(memory_key) - CHAR_LENGTH(SUBSTRING_INDEX(memory_key, '/', -1)) - 1 ) WHERE namespace IS NULL AND memory_key LIKE '%/%'"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $backfill_sql );
	}

	// -----------------------------------------------------------------------
	// Relationship CRUD
	// -----------------------------------------------------------------------

	/** Look up the actual endpoints before authorizing a relationship operation. */
	public static function get_relationship_by_id( int $id ): ?array {
		// No core CRUD API exists for these custom tables. Identifiers use only core-validated wpdb prefix/fixed suffixes; values use prepare or explicit CRUD formats. Fresh reads avoid stale relationship/permission data.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$table = self::relationships_table_name();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $id ), ARRAY_A );
		return $row ?: null;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Both endpoints must be visible; never expose restricted neighbors. */
	public static function can_access_relationship( array $rel ): bool {
		foreach ( array( 'source_id', 'target_id' ) as $field ) {
			$entry = self::get_by_id( (int) $rel[ $field ] );
			if ( ! $entry || ! Botcreds_Memory_Access_Control::can_access_key( $entry['key'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Create a supported relationship; return the existing link on duplicate insertion. */
	public static function create_relationship( int $source_id, int $target_id, string $rel_type = 'references' ): ?array {
		// No core CRUD API exists for these custom tables. Identifiers use only core-validated wpdb prefix/fixed suffixes; values use prepare or explicit CRUD formats. Fresh reads avoid stale relationship/permission data.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;

		if ( ! in_array( $rel_type, array( 'references', 'parent', 'see-also', 'supersedes' ), true ) ) {
			return null;
		}

		// Prevent self-references.
		if ( $source_id === $target_id ) {
			return null;
		}

		// Validate both entries exist.
		$source = self::get_by_id( $source_id );
		$target = self::get_by_id( $target_id );
		if ( ! $source || ! $target ) {
			return null;
		}

		$rel_table = self::relationships_table_name();
		$rel_type  = sanitize_text_field( $rel_type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$rel_table,
			array(
				'source_id'  => $source_id,
				'target_id'  => $target_id,
				'rel_type'   => $rel_type,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);

		if ( ! $wpdb->insert_id ) {
			// Maybe already exists (unique key). Try to fetch it.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM `{$rel_table}` WHERE source_id = %d AND target_id = %d AND rel_type = %s",
					$source_id, $target_id, $rel_type
				),
				ARRAY_A
			);
			return $existing ? self::format_relationship( $existing ) : null;
		}

		return array(
			'id'         => (int) $wpdb->insert_id,
			'source_id'  => $source_id,
			'target_id'  => $target_id,
			'rel_type'   => $rel_type,
			'created_at' => current_time( 'mysql', true ),
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Get all relationships for an entry (both outgoing and incoming).
	 *
	 * @param int $entry_id The entry ID.
	 * @return array { outgoing: array[], incoming: array[] }
	 */
	public static function get_relationships( int $entry_id ): array {
		// No core CRUD API exists for these custom tables. Identifiers use only core-validated wpdb prefix/fixed suffixes; values use prepare or explicit CRUD formats. Fresh reads avoid stale relationship/permission data.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$rel_table = self::relationships_table_name();
		$mem_table = self::table_name();

		// Outgoing relationships (this entry is the source).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$outgoing = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, t.memory_key AS target_key
				 FROM `{$rel_table}` r
				 JOIN `{$mem_table}` t ON r.target_id = t.id
				 WHERE r.source_id = %d
				 ORDER BY r.created_at DESC",
				$entry_id
			),
			ARRAY_A
		);

		// Incoming relationships (this entry is the target).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$incoming = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, s.memory_key AS source_key
				 FROM `{$rel_table}` r
				 JOIN `{$mem_table}` s ON r.source_id = s.id
				 WHERE r.target_id = %d
				 ORDER BY r.created_at DESC",
				$entry_id
			),
			ARRAY_A
		);

		return array(
			'outgoing' => array_values( array_filter( array_map( array( __CLASS__, 'format_relationship' ), $outgoing ?: array() ), array( __CLASS__, 'can_access_relationship' ) ) ),
			'incoming' => array_values( array_filter( array_map( array( __CLASS__, 'format_relationship_incoming' ), $incoming ?: array() ), array( __CLASS__, 'can_access_relationship' ) ) ),
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete a relationship by ID.
	 *
	 * @param int $rel_id The relationship ID.
	 * @return bool True if deleted.
	 */
	public static function delete_relationship( int $rel_id ): bool {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) ) {
			$relationship = self::get_relationship_by_id( $rel_id );
			if ( ! $relationship || ! self::can_access_relationship( $relationship ) ) { return false; }
		}
		global $wpdb;
		$rel_table = self::relationships_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( $rel_table, array( 'id' => $rel_id ), array( '%d' ) );
		return $deleted > 0;
	}

	/**
	 * Count relationships by type.
	 *
	 * @return array Array of { rel_type: string, count: int }.
	 */
	public static function count_relationships_by_type(): array {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! current_user_can( 'manage_options' ) ) {
			global $wpdb; $table = self::relationships_table_name(); $counts = array();
			// Fixed plugin table identifier; only relationship metadata is read before authorization.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results( "SELECT source_id,target_id,rel_type FROM `{$table}`", ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) { if ( self::can_access_relationship( $row ) ) { $counts[ $row['rel_type'] ] = ( $counts[ $row['rel_type'] ] ?? 0 ) + 1; } }
			arsort( $counts ); $result = array();
			foreach ( $counts as $type => $count ) { $result[] = array( 'rel_type' => $type, 'count' => $count ); }
			return $result;
		}
		// No core CRUD API exists for these custom tables. Identifiers use only core-validated wpdb prefix/fixed suffixes; values use prepare or explicit CRUD formats. Fresh reads avoid stale relationship/permission data.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$rel_table = self::relationships_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT rel_type, COUNT(*) as count FROM `{$rel_table}` GROUP BY rel_type ORDER BY count DESC",
			ARRAY_A
		);

		if ( ! $rows ) {
			return array();
		}

		return array_map(
			function ( $row ) {
				return array(
					'rel_type' => $row['rel_type'],
					'count'    => (int) $row['count'],
				);
			},
			$rows
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Format a relationship row for API output (outgoing).
	 *
	 * @param array $row Raw DB row.
	 * @return array Formatted.
	 */
	private static function format_relationship( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'source_id'  => (int) $row['source_id'],
			'target_id'  => (int) $row['target_id'],
			'target_key' => $row['target_key'] ?? '',
			'rel_type'   => $row['rel_type'],
			'created_at' => $row['created_at'],
		);
	}

	/**
	 * Format a relationship row for API output (incoming).
	 *
	 * @param array $row Raw DB row.
	 * @return array Formatted.
	 */
	private static function format_relationship_incoming( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'source_id'  => (int) $row['source_id'],
			'source_key' => $row['source_key'] ?? '',
			'target_id'  => (int) $row['target_id'],
			'rel_type'   => $row['rel_type'],
			'created_at' => $row['created_at'],
		);
	}
}
