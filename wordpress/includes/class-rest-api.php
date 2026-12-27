<?php
/**
 * REST API endpoints for BotCreds Agent Memory.
 *
 * All endpoints are under /wp-json/botcreds-memory/v1/.
 *
 * @package BotCreds_Agent_Memory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and handles all REST API routes for the memory store.
 */
class Botcreds_Memory_REST_API {

	/**
	 * REST namespace.
	 */
	const NAMESPACE = 'botcreds-memory/v1';

	/**
	 * Register all REST routes.
	 */
	public static function register_routes(): void {

		register_rest_route( self::NAMESPACE, '/curated/snapshot', array(
			'methods' => 'GET',
			'callback' => array( __CLASS__, 'curated_snapshot' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
		) );

		register_rest_route( self::NAMESPACE, '/curated/search', array(
			'methods' => 'POST',
			'callback' => array( __CLASS__, 'curated_search' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
		) );

		// GET /entries — List/search entries.
		register_rest_route( self::NAMESPACE, '/entries', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_entries' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
			'args'                => array(
				'key'             => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'namespace'       => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'tag'             => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'tags'            => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'search'          => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'limit'           => array(
					'type'              => 'integer',
					'default'           => 20,
					'minimum'           => 1,
					'maximum'           => 100,
					'sanitize_callback' => 'absint',
				),
				'min_similarity' => array(
					'type' => 'number', 'minimum' => -1, 'maximum' => 1, 'default' => -1,
					'description' => 'Minimum semantic similarity; exact text matches are retained.',
				),
				'offset'          => array(
					'type'              => 'integer',
					'default'           => 0,
					'minimum'           => 0,
					'sanitize_callback' => 'absint',
				),
				'include_expired' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
		) );

		// GET /entries/by-key — Get single entry by exact key.
		register_rest_route( self::NAMESPACE, '/entries/by-key', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_entry_by_key' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
			'args'                => array(
				'key' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );

		// POST /entries — Create or update entry (upsert).
		register_rest_route( self::NAMESPACE, '/entries', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'upsert_entry' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
			'args'                => array(
				'key'        => array(
					'type'     => 'string',
					'required' => true,
				),
				'value'      => array(
					'type'     => 'string',
					'required' => true,
				),
				'tags'       => array(
					'type' => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'expected_value_hash' => array(
					'type' => array( 'string', 'null' ),
					'description' => 'Optional SHA-256 precondition on the current exact value. Null requires a new key.',
				),
				'author'     => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'expires_at' => array(
					'type' => array( 'string', 'null' ),
				),
			),
		) );

		// Distinct route: an older server cannot silently ignore the precondition.
		register_rest_route( self::NAMESPACE, '/entries/conditional', array(
			'methods' => 'POST',
			'callback' => array( __CLASS__, 'conditional_upsert_entry' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
			'args' => array(
				'key' => array( 'type' => 'string', 'required' => true ),
				'value' => array( 'type' => 'string', 'required' => true ),
				'expected_value_hash' => array( 'type' => array( 'string', 'null' ) ),
			),
		) );

		// DELETE /entries/by-key — Delete entry by exact key.
		register_rest_route( self::NAMESPACE, '/entries/by-key', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'delete_entry' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
			'args'                => array(
				'key' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );

		// GET /entries/{key}/relationships — List relationships for an entry.
		register_rest_route( self::NAMESPACE, '/entries/(?P<key>[a-zA-Z0-9/_\-\.]+)/relationships', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_relationships' ),
				'permission_callback' => array( __CLASS__, 'check_auth' ),
			),
		) );

		// POST /entries/{key}/relationships — Create a relationship.
		register_rest_route( self::NAMESPACE, '/entries/(?P<key>[a-zA-Z0-9/_\-\.]+)/relationships', array(
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create_relationship' ),
				'permission_callback' => array( __CLASS__, 'check_auth' ),
				'args'                => array(
					'target_key' => array(
						'type'     => 'string',
						'required' => true,
					),
					'rel_type'   => array(
						'type'    => 'string',
						'default' => 'references',
					),
				),
			),
		) );

		// DELETE /entries/{key}/relationships/{id} — Delete a relationship.
		register_rest_route( self::NAMESPACE, '/entries/(?P<key>[a-zA-Z0-9/_\-\.]+)/relationships/(?P<rel_id>[0-9]+)', array(
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'delete_relationship' ),
				'permission_callback' => array( __CLASS__, 'check_auth' ),
			),
		) );

		// GET /relationships/stats — Relationship counts by type.
		register_rest_route( self::NAMESPACE, '/relationships/stats', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_relationship_stats' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
		) );

		// GET /status — Plugin status.
		register_rest_route( self::NAMESPACE, '/status', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_status' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
		) );

		// GET /namespaces — List all namespaces with entry counts.
		register_rest_route( self::NAMESPACE, '/namespaces', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_namespaces' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
		) );

		// GET /tags — List all tags with entry counts.
		register_rest_route( self::NAMESPACE, '/tags', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_tags' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
		) );

		// GET /entries/revisions — Get revision history for a key.
		register_rest_route( self::NAMESPACE, '/entries/revisions', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_entry_revisions' ),
			'permission_callback' => array( __CLASS__, 'check_auth' ),
			'args'                => array(
				'key'   => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'limit' => array(
					'type'              => 'integer',
					'default'           => 20,
					'minimum'           => 1,
					'maximum'           => 100,
					'sanitize_callback' => 'absint',
				),
			),
		) );
	}

	/**
	 * Permission callback: user must be authenticated.
	 *
	 * @return bool|WP_Error
	 */
	public static function check_auth(): bool {
		return is_user_logged_in() && Botcreds_Memory_Access_Control::can_use_api();
	}

	/** OpenClaw lexical searches must not implicitly call an embedding provider. */
	public static function curated_search( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		$prefix = $body['key'] ?? null;
		$query = $body['search'] ?? null;
		$limit = $body['limit'] ?? null;
		$semantic = $body['semantic'] ?? null;
		if ( ! is_string( $prefix ) || strlen( $prefix ) > 128
			|| ! preg_match( '~\A[A-Za-z0-9_-]+(?:/(?!\.{1,2}/)[A-Za-z0-9_.-]+)*/\z~', $prefix )
			|| ! is_string( $query ) || '' === trim( $query ) || strlen( $query ) > 1024
			|| ! is_int( $limit ) || $limit < 1 || $limit > 10
			|| ( null !== $semantic && true !== $semantic ) ) {
			return new WP_Error( 'curated_search_invalid', 'Invalid curated search parameters.', array( 'status' => 400 ) );
		}
		if ( ! Botcreds_Memory_Access_Control::can_access_key( $prefix ) ) {
			return new WP_Error( 'botcreds_memory_forbidden', 'Access denied.', array( 'status' => 403 ) );
		}
		if ( true === $semantic ) {
			if ( ! Botcreds_Memory_Embeddings::is_enabled() ) {
				return new WP_Error( 'curated_semantic_unavailable', 'Semantic search is not configured.', array( 'status' => 503 ) );
			}
			$rows = Botcreds_Memory_Embeddings::search_entries( $query, array( 'key_prefix' => $prefix ), (int) $limit );
			if ( ! Botcreds_Memory_Access_Control::can_access_key( $prefix ) ) {
				return new WP_Error( 'botcreds_memory_forbidden', 'Access denied.', array( 'status' => 403 ) );
			}
			if ( Botcreds_Memory_Embeddings::last_error() ) {
				return new WP_Error( 'curated_semantic_failed', 'Semantic search did not complete.', array( 'status' => 502 ) );
			}
			return new WP_REST_Response( array( 'entries' => $rows, 'total' => count( $rows ) ), 200,
				array( 'Cache-Control' => 'private, no-store' ) );
		}
		$result = Botcreds_Memory_DB::list_entries( array(
			'key_prefix' => $prefix, 'search' => $query, 'limit' => (int) $limit,
		) );
		$rows = Botcreds_Memory_Access_Control::filter_entries( $result['entries'] );
		return new WP_REST_Response( array( 'entries' => $rows, 'total' => count( $rows ) ), 200,
			array( 'Cache-Control' => 'private, no-store' ) );
	}

	/** Return bounded fingerprints only; never infer deletions from a partial view. */
	public static function curated_snapshot( WP_REST_Request $request ) {
		$prefix = $request->get_param( 'prefix' );
		$limit = $request->get_param( 'limit' );
		if ( ! is_string( $prefix ) || strlen( $prefix ) > 128
			|| ! preg_match( '~\A[A-Za-z0-9_-]+(?:/(?!\.{1,2}/)[A-Za-z0-9_.-]+)*/\z~', $prefix )
			|| ! is_string( $limit ) || ! preg_match( '/\A(?:[1-9]|[1-4][0-9]|50)\z/', $limit ) ) {
			return new WP_Error( 'curated_snapshot_invalid', 'An exact slash-terminated prefix and a limit of 1–50 are required.', array( 'status' => 400 ) );
		}
		if ( ! Botcreds_Memory_Access_Control::can_access_key( $prefix ) ) {
			return new WP_Error( 'botcreds_memory_forbidden', 'Access denied.', array( 'status' => 403 ) );
		}
		$result = Botcreds_Memory_DB::list_entries( array( 'key_prefix' => $prefix, 'limit' => (int) $limit + 1 ) );
		$rows = Botcreds_Memory_Access_Control::filter_entries( $result['entries'] );
		if ( empty( $result['complete'] ) || count( $rows ) !== count( $result['entries'] ) ) {
			return new WP_Error( 'curated_snapshot_unavailable', 'A complete curated view is unavailable.', array( 'status' => 409 ) );
		}
		$fingerprints = array();
		foreach ( $rows as $row ) {
			if ( 0 !== strpos( $row['key'], $prefix ) ) {
				return new WP_Error( 'curated_snapshot_unavailable', 'A complete curated view is unavailable.', array( 'status' => 409 ) );
			}
			$fingerprints[] = array( 'key' => $row['key'], 'hash' => hash( 'sha256', $row['value'] ) );
		}
		return new WP_REST_Response( array( 'prefix' => $prefix, 'complete' => true, 'entries' => $fingerprints ), 200,
			array( 'Cache-Control' => 'private, no-store' ) );
	}

	/**
	 * GET /entries — List and search memory entries.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_entries( WP_REST_Request $request ) {
		$search = $request->get_param( 'search' );

		// If search is provided and vector mode is enabled, do semantic search.
		if ( ! empty( $search ) && Botcreds_Memory_Embeddings::is_enabled() ) {
			return self::semantic_search( $request );
		}

		// Build tags array — merge ?tags= (CSV) and ?tag= (single).
		$tags = array();
		if ( ! empty( $request->get_param( 'tags' ) ) ) {
			$tags = array_map( 'trim', explode( ',', $request->get_param( 'tags' ) ) );
		}
		if ( ! empty( $request->get_param( 'tag' ) ) ) {
			$single_tags = array_map( 'trim', explode( ',', $request->get_param( 'tag' ) ) );
			$tags        = array_unique( array_merge( $tags, $single_tags ) );
		}

		// Standard list with optional filters.
		$args = array(
			'key_prefix'      => $request->get_param( 'key' ) ?? '',
			'namespace'       => $request->get_param( 'namespace' ) ?? '',
			'tags'            => $tags,
			'search'          => $search ?? '',
			'limit'           => $request->get_param( 'limit' ),
			'offset'          => $request->get_param( 'offset' ),
			'include_expired' => $request->get_param( 'include_expired' ),
		);

		$result  = Botcreds_Memory_DB::list_entries( $args );
		$entries = Botcreds_Memory_Access_Control::filter_entries( $result['entries'] );

		return new WP_REST_Response( array(
			'entries' => $entries,
			'total'   => count( $entries ),
		), 200 );
	}

	/**
	 * Perform semantic search using embeddings.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response
	 */
	private static function semantic_search( WP_REST_Request $request ): WP_REST_Response {
		$query  = $request->get_param( 'search' );
		$limit  = $request->get_param( 'limit' ) ?: 20;

		$filter_args = array(
			'key_prefix'      => $request->get_param( 'key' ) ?? '',
			'namespace'       => $request->get_param( 'namespace' ) ?? '',
			'include_expired' => $request->get_param( 'include_expired' ),
		);

		$tags = array();
		foreach ( array( 'tags', 'tag' ) as $param ) {
			if ( $request->get_param( $param ) ) {
				$tags = array_merge( $tags, array_map( 'trim', explode( ',', $request->get_param( $param ) ) ) );
			}
		}
		$filter_args['tags'] = array_unique( $tags );
		$results = Botcreds_Memory_Embeddings::search_entries( $query, $filter_args, (int) $limit, (float) ( $request->get_param( 'min_similarity' ) ?? -1.0 ) );

		return new WP_REST_Response( array(
			'entries' => $results,
			'total'   => count( $results ),
		), 200 );
	}

	/**
	 * GET /entries/by-key — Get a single entry by exact key.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_entry_by_key( WP_REST_Request $request ) {
		$key = $request->get_param( 'key' );

		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) {
			return new WP_Error(
				'botcreds_memory_forbidden',
				'You do not have access to this key namespace.',
				array( 'status' => 403 )
			);
		}

		$entry = Botcreds_Memory_DB::get_by_key( $key );

		if ( ! $entry ) {
			return new WP_Error(
				'botcreds_memory_not_found',
				'Entry not found.',
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( $entry, 200 );
	}

	/**
	 * POST /entries — Create or update a memory entry (upsert by key).
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function conditional_upsert_entry( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'expected_value_hash' ) ) {
			return new WP_Error( 'botcreds_memory_invalid_precondition', 'A value precondition is required.', array( 'status' => 400 ) );
		}
		return self::upsert_entry( $request );
	}

	public static function upsert_entry( WP_REST_Request $request ) {
		$key = sanitize_text_field( $request->get_param( 'key' ) );

		if ( empty( $key ) ) {
			return new WP_Error(
				'botcreds_memory_invalid_key',
				'Key is required.',
				array( 'status' => 400 )
			);
		}

		// Access control check.
		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) {
			return new WP_Error(
				'botcreds_memory_forbidden',
				'You do not have access to this key namespace.',
				array( 'status' => 403 )
			);
		}

		if ( class_exists( 'Botcreds_Memory_Applications', false ) && Botcreds_Memory_Applications::protected_key( $key ) ) {
			return new WP_Error( 'botcreds_memory_managed_key', 'Revise, review and apply the originating proposal instead of overwriting managed memory.', array( 'status' => 409 ) );
		}

		$data = array(
			'key'   => $key,
			'value' => $request->get_param( 'value' ) ?? '',
		);

		$conditional = $request->has_param( 'expected_value_hash' );
		if ( $conditional ) {
			$expected = $request->get_param( 'expected_value_hash' );
			if ( null !== $expected && ( ! is_string( $expected ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $expected ) ) ) {
				return new WP_Error( 'botcreds_memory_invalid_precondition', 'Use a SHA-256 value hash or null.', array( 'status' => 400 ) );
			}
			// Keep this operation value-only so it cannot replace a concurrent metadata edit.
			if ( $request->has_param( 'tags' ) || $request->has_param( 'author' ) || $request->has_param( 'expires_at' ) ) {
				return new WP_Error( 'botcreds_memory_invalid_precondition', 'Conditional writes cannot change metadata.', array( 'status' => 400 ) );
			}
			$data['expected_value_hash'] = $expected;
		}

		if ( $request->get_param( 'tags' ) !== null ) {
			$data['tags'] = $request->get_param( 'tags' );
		}

		if ( $request->get_param( 'author' ) !== null ) {
			$data['author'] = $request->get_param( 'author' );
		}

		if ( $request->has_param( 'expires_at' ) ) {
			$data['expires_at'] = $request->get_param( 'expires_at' );
		}

		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) && ! Botcreds_Memory_Agent_Scope::can_upsert( $data ) ) { return new WP_Error( 'botcreds_memory_forbidden', 'The proposed entry does not satisfy your read policy.', array( 'status' => 403 ) ); }
		$entry = Botcreds_Memory_DB::upsert( $data );

		if ( ! $entry && $conditional ) {
			return new WP_Error( 'botcreds_memory_precondition_failed', 'Conditional write was not confirmed. Read the current entry before retrying.', array( 'status' => 409 ) );
		}

		if ( ! $entry ) {
			return new WP_Error(
				'botcreds_memory_save_failed',
				'Failed to save entry.',
				array( 'status' => 500 )
			);
		}

		// Schedule embedding generation if vector mode is enabled.
		Botcreds_Memory_Embeddings::schedule_embed( $entry['id'] );

		return new WP_REST_Response( $entry, 200 );
	}

	/**
	 * DELETE /entries/by-key — Delete a memory entry by exact key.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_entry( WP_REST_Request $request ) {
		$key = $request->get_param( 'key' );

		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) {
			return new WP_Error(
				'botcreds_memory_forbidden',
				'You do not have access to this key namespace.',
				array( 'status' => 403 )
			);
		}

		$deleted = Botcreds_Memory_DB::delete_by_key( $key );

		if ( ! $deleted ) {
			return new WP_Error(
				'botcreds_memory_not_found',
				'Entry not found.',
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( array(
			'deleted' => true,
			'key'     => $key,
		), 200 );
	}

	/**
	 * GET /entries/revisions — Return revision history for a memory key.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_entry_revisions( WP_REST_Request $request ) {
		$key = $request->get_param( 'key' );

		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) {
			return new WP_Error(
				'botcreds_memory_forbidden',
				'You do not have access to this key namespace.',
				array( 'status' => 403 )
			);
		}

		$entry = Botcreds_Memory_DB::get_by_key( $key, true );

		if ( ! $entry ) {
			return new WP_Error(
				'botcreds_memory_not_found',
				'Entry not found.',
				array( 'status' => 404 )
			);
		}

		$limit     = (int) $request->get_param( 'limit' );
		$revisions = Botcreds_Memory_DB::get_revisions( $entry['id'], $limit );

		return new WP_REST_Response( array(
			'key'       => $key,
			'revisions' => $revisions,
		), 200 );
	}

	/**
	 * GET /namespaces — Return all namespaces with entry counts.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_namespaces(): WP_REST_Response {
		$namespaces = Botcreds_Memory_DB::list_namespaces();
		return new WP_REST_Response( array( 'namespaces' => $namespaces ), 200 );
	}

	/**
	 * GET /tags — Return all tags with entry counts.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_tags(): WP_REST_Response {
		$tags = Botcreds_Memory_DB::list_tags();
		return new WP_REST_Response( array( 'tags' => $tags ), 200 );
	}

	/**
	 * GET /entries/{key}/relationships — List relationships for an entry.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_relationships( WP_REST_Request $request ) {
		$key = $request->get_param( 'key' );

		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) {
			return new WP_Error( 'botcreds_memory_forbidden', 'Access denied.', array( 'status' => 403 ) );
		}

		$entry = Botcreds_Memory_DB::get_by_key( $key, true );
		if ( ! $entry ) {
			return new WP_Error( 'botcreds_memory_not_found', 'Entry not found.', array( 'status' => 404 ) );
		}

		$rels = Botcreds_Memory_DB::get_relationships( $entry['id'] );
		return new WP_REST_Response( $rels, 200 );
	}

	/**
	 * POST /entries/{key}/relationships — Create a relationship.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_relationship( WP_REST_Request $request ) {
		$key        = $request->get_param( 'key' );
		$target_key = sanitize_text_field( $request->get_param( 'target_key' ) );
		$rel_type   = sanitize_text_field( $request->get_param( 'rel_type' ) ) ?: 'references';

		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) || ! Botcreds_Memory_Access_Control::can_access_key( $target_key ) ) {
			return new WP_Error( 'botcreds_memory_forbidden', 'Access denied.', array( 'status' => 403 ) );
		}

		$source = Botcreds_Memory_DB::get_by_key( $key, true );
		$target = Botcreds_Memory_DB::get_by_key( $target_key, true );
		if ( ! $source || ! $target ) {
			return new WP_Error( 'botcreds_memory_not_found', 'Source or target entry not found.', array( 'status' => 404 ) );
		}

		$rel = Botcreds_Memory_DB::create_relationship( $source['id'], $target['id'], $rel_type );
		if ( ! $rel ) {
			return new WP_Error( 'botcreds_memory_rel_failed', 'Could not create relationship.', array( 'status' => 500 ) );
		}

		return new WP_REST_Response( $rel, 201 );
	}

	/**
	 * DELETE /entries/{key}/relationships/{id} — Delete a relationship.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_relationship( WP_REST_Request $request ) {
		$key    = $request->get_param( 'key' );
		$rel_id = (int) $request->get_param( 'rel_id' );

		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) {
			return new WP_Error( 'botcreds_memory_forbidden', 'Access denied.', array( 'status' => 403 ) );
		}

		$rel = Botcreds_Memory_DB::get_relationship_by_id( $rel_id );
		$source = Botcreds_Memory_DB::get_by_key( $key, true );
		if ( ! $rel || ! $source || (int) $rel['source_id'] !== (int) $source['id']
			|| ! Botcreds_Memory_DB::can_access_relationship( $rel ) ) {
			return new WP_Error( 'botcreds_memory_forbidden', 'Relationship not found or access denied.', array( 'status' => 403 ) );
		}

		$deleted = Botcreds_Memory_DB::delete_relationship( $rel_id );
		if ( ! $deleted ) {
			return new WP_Error( 'botcreds_memory_not_found', 'Relationship not found.', array( 'status' => 404 ) );
		}

		return new WP_REST_Response( array( 'deleted' => true, 'id' => $rel_id ), 200 );
	}

	/**
	 * GET /relationships/stats — Relationship counts by type.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_relationship_stats(): WP_REST_Response {
		$stats = Botcreds_Memory_DB::count_relationships_by_type();
		return new WP_REST_Response( array( 'relationships' => $stats ), 200 );
	}

	/**
	 * GET /status — Return plugin status information.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_status(): WP_REST_Response {
		$total    = Botcreds_Memory_DB::count_entries();
		$embedded = Botcreds_Memory_DB::count_embedded();

		return new WP_REST_Response( array(
			'version'             => BOTCREDS_MEMORY_VERSION,
			'entries'             => $total,
			'vector_mode_enabled' => Botcreds_Memory_Embeddings::is_enabled(),
			'embeddings_coverage' => "{$embedded}/{$total}",
		), 200 );
	}
}
