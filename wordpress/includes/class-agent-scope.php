<?php
/** Agent-bound context and restrictive visibility/taxonomy policy. No new authentication. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Botcreds_Memory_Agent_Scope {
	const USER_META = 'botcreds_memory_agent_scope';
	const POLICY_PREFIX = 'botcreds_memory_policy_';

	private static function strings( $value, int $max = 128 ): bool {
		if ( ! is_array( $value ) || array_values( $value ) !== $value || count( $value ) > 100 ) { return false; }
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || '' === $item || strlen( $item ) > $max || trim( $item ) !== $item || preg_match( '/[\x00-\x1f\x7f]/', $item ) || ! preg_match( '//u', $item ) ) { return false; }
		}
		return count( array_unique( $value ) ) === count( $value );
	}
	public static function normalize_policy( $input ) {
		$fields = array( 'schema', 'visibility', 'owner', 'teams', 'users', 'namespace', 'tags' );
		if ( ! is_array( $input ) || array_diff( array_keys( $input ), $fields ) ) { return null; }
		$p = array_merge( array( 'schema' => 1, 'visibility' => 'shared', 'owner' => 0, 'teams' => array(), 'users' => array(), 'namespace' => '', 'tags' => array() ), $input );
		if ( 1 !== $p['schema'] || ! in_array( $p['visibility'], array( 'shared', 'private', 'team', 'restricted' ), true ) || ! is_int( $p['owner'] ) || $p['owner'] < 0 || ( 'shared' !== $p['visibility'] && $p['owner'] < 1 )
			|| ! self::strings( $p['teams'], 64 ) || ! self::strings( $p['tags'] ) || ! is_string( $p['namespace'] ) || strlen( $p['namespace'] ) > 255 || trim( $p['namespace'] ) !== $p['namespace'] || preg_match( '/[\x00-\x1f\x7f]/', $p['namespace'] ) || ! preg_match( '//u', $p['namespace'] )
			|| ! is_array( $p['users'] ) || array_values( $p['users'] ) !== $p['users'] || count( $p['users'] ) > 100 ) { return null; }
		foreach ( $p['users'] as $id ) { if ( ! is_int( $id ) || $id < 1 ) { return null; } }
		if ( count( array_unique( $p['users'] ) ) !== count( $p['users'] ) || ( 'team' === $p['visibility'] && ! $p['teams'] ) || ( 'restricted' === $p['visibility'] && ! $p['users'] ) ) { return null; }
		return $p;
	}
	public static function normalize_agent( $input ) {
		if ( ! is_array( $input ) || array_diff( array_keys( $input ), array( 'schema', 'namespaces', 'tags', 'teams', 'loadouts' ) ) ) { return null; }
		$p = array_merge( array( 'schema' => 1, 'namespaces' => null, 'tags' => null, 'teams' => array(), 'loadouts' => array() ), $input );
		foreach ( array( 'namespaces', 'tags' ) as $key ) { if ( null !== $p[ $key ] && ! self::strings( $p[ $key ], 'namespaces' === $key ? 255 : 128 ) ) { return null; } }
		if ( 1 !== $p['schema'] || ! self::strings( $p['teams'], 64 ) || ! is_array( $p['loadouts'] ) || count( $p['loadouts'] ) > 16 ) { return null; }
		foreach ( $p['loadouts'] as $name => $loadout ) {
			if ( ! is_string( $name ) || ! preg_match( '/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $name ) || ! is_array( $loadout ) || array_diff( array_keys( $loadout ), array( 'keys', 'namespaces', 'tags', 'all_authorized', 'limit', 'max_bytes' ) ) ) { return null; }
			$l = array_merge( array( 'keys' => array(), 'namespaces' => array(), 'tags' => array(), 'all_authorized' => false, 'limit' => 20, 'max_bytes' => 32768 ), $loadout );
			if ( ! self::strings( $l['keys'], 255 ) || ! self::strings( $l['namespaces'], 255 ) || ! self::strings( $l['tags'] ) || ! is_bool( $l['all_authorized'] ) || ! is_int( $l['limit'] ) || $l['limit'] < 1 || $l['limit'] > 100 || ! is_int( $l['max_bytes'] ) || $l['max_bytes'] < 1024 || $l['max_bytes'] > 262144
				|| ( ! $l['all_authorized'] && ! $l['keys'] && ! $l['namespaces'] && ! $l['tags'] ) || ( $l['all_authorized'] && ( $l['keys'] || $l['namespaces'] || $l['tags'] ) ) ) { return null; }
			$p['loadouts'][ $name ] = $l;
		}
		return $p;
	}
	public static function agent( int $user_id ) {
		$raw = get_user_meta( $user_id, self::USER_META, true );
		return '' === $raw && ! metadata_exists( 'user', $user_id, self::USER_META ) ? self::normalize_agent( array() ) : self::normalize_agent( $raw );
	}
	public static function option_name( string $kind, string $identity ): string { return self::POLICY_PREFIX . hash( 'sha256', $kind . "\0" . $identity ); }
	public static function policy( string $kind, string $identity ) {
		global $wpdb;
		$missing = new stdClass();
		$raw = get_option( self::option_name( $kind, $identity ), $missing );
		if ( ! empty( $wpdb->last_error ) ) { return null; }
		return $missing === $raw ? self::normalize_policy( array() ) : self::normalize_policy( $raw );
	}
	private static function namespace_matches( string $namespace, array $allowed ): bool {
		foreach ( $allowed as $prefix ) { if ( $namespace === $prefix || 0 === strpos( $namespace, rtrim( $prefix, '/' ) . '/' ) ) { return true; } }
		return false;
	}
	private static function taxonomy( array $agent, string $namespace, array $tags, bool $new_key = false ): bool {
		return ( null === $agent['namespaces'] || self::namespace_matches( $namespace, $agent['namespaces'] ) )
			&& ( $new_key || null === $agent['tags'] || (bool) array_intersect( $tags, $agent['tags'] ) );
	}
	private static function visibility( array $policy, array $agent, int $user_id ): bool {
		return 'shared' === $policy['visibility'] || $policy['owner'] === $user_id
			|| ( 'team' === $policy['visibility'] && (bool) array_intersect( $policy['teams'], $agent['teams'] ) )
			|| ( 'restricted' === $policy['visibility'] && in_array( $user_id, $policy['users'], true ) );
	}
	public static function can_scope( string $scope, int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		if ( $user_id < 1 ) { return false; }
		if ( user_can( $user_id, 'manage_options' ) ) { return true; }
		$agent = self::agent( $user_id ); $policy = self::policy( 'scope', $scope );
		return $agent && $policy && self::visibility( $policy, $agent, $user_id )
			&& self::taxonomy( $agent, '' !== $policy['namespace'] ? $policy['namespace'] : $scope, $policy['tags'] );
	}
	public static function can_entry( array $entry, int $user_id = 0, bool $new_key = false ): bool {
		$user_id = $user_id ?: get_current_user_id();
		if ( $user_id < 1 ) { return false; }
		if ( user_can( $user_id, 'manage_options' ) ) { return true; }
		$key = $entry['key'] ?? ''; $agent = self::agent( $user_id ); $policy = self::policy( 'key', $key );
		if ( ! $agent || ! $policy || ! self::visibility( $policy, $agent, $user_id ) ) { return false; }
		$tags = $entry['tags'] ?? array(); if ( is_string( $tags ) ) { $tags = '' === $tags ? array() : explode( ',', $tags ); }
		if ( ! is_array( $tags ) || ! self::taxonomy( $agent, (string) ( $entry['namespace'] ?? '' ), $tags, $new_key ) ) { return false; }
		if ( 0 === strncasecmp( $key, 'derived-memory/', 15 ) ) {
			if ( ! preg_match( '#\Aderived-memory/([a-f0-9]{64})/[a-f0-9]{64}\z#', $key, $match ) ) { return false; }
			$grants = get_option( Botcreds_Memory_Archive::SCOPES, array() );
			if ( ! is_array( $grants ) ) { return false; }
			foreach ( array_keys( $grants ) as $scope ) { if ( hash_equals( hash( 'sha256', (string) $scope ), $match[1] ) ) { return self::can_scope( (string) $scope, $user_id ); } }
			return false;
		}
		return true;
	}
	public static function can_key( string $key, int $user_id = 0 ): bool {
		$entry = Botcreds_Memory_DB::entry_metadata( $key );
		if ( $entry ) { return self::can_entry( $entry, $user_id ); }
		$namespace = false !== strpos( $key, '/' ) ? substr( $key, 0, strrpos( $key, '/' ) ) : '';
		return self::can_entry( array( 'key' => $key, 'namespace' => $namespace, 'tags' => array() ), $user_id, true );
	}
	public static function can_upsert( array $data ): bool {
		$key = sanitize_text_field( $data['key'] ?? '' );
		if ( ! Botcreds_Memory_Access_Control::can_access_key( $key ) ) { return false; }
		$entry = Botcreds_Memory_DB::entry_metadata( $key );
		$key = $entry['key'] ?? $key;
		$tags = array_key_exists( 'tags', $data ) ? array_map( 'sanitize_text_field', (array) $data['tags'] ) : ( '' === ( $entry['tags'] ?? '' ) ? array() : explode( ',', $entry['tags'] ) );
		return self::can_entry( array( 'key' => $key, 'namespace' => false !== strpos( $key, '/' ) ? substr( $key, 0, strrpos( $key, '/' ) ) : '', 'tags' => $tags ) );
	}
	public static function register_routes(): void {
		register_rest_route( 'botcreds-memory/v1', '/agent-scope', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_agent' ), 'permission_callback' => array( __CLASS__, 'reader_permission' ) ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_agent' ), 'permission_callback' => array( __CLASS__, 'admin_permission' ) ),
		) );
		register_rest_route( 'botcreds-memory/v1', '/visibility', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_policy' ), 'permission_callback' => array( __CLASS__, 'admin_permission' ) ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_policy' ), 'permission_callback' => array( __CLASS__, 'admin_permission' ) ),
		) );
		register_rest_route( 'botcreds-memory/v1', '/context', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'context' ), 'permission_callback' => array( __CLASS__, 'reader_permission' ) ) );
	}
	public static function admin_permission(): bool { return current_user_can( 'manage_options' ); }
	public static function reader_permission(): bool { return is_user_logged_in() && Botcreds_Memory_Access_Control::can_use_api(); }
	private static function error( string $message, int $status = 400 ) { return new WP_Error( 'agent_scope_invalid', $message, array( 'status' => $status ) ); }
	public static function get_agent( WP_REST_Request $request ) {
		if ( ! self::reader_permission() ) { return self::error( 'Memory access required.', 403 ); }
		$user_id = get_current_user_id(); $selected = $request->get_param( 'user_id' );
		if ( null !== $selected && ! is_int( $selected ) && ! is_string( $selected ) ) { return self::error( 'Supply a scalar user ID.' ); }
		if ( null !== $selected && (string) $selected !== (string) $user_id ) {
			if ( ! self::admin_permission() || ! ctype_digit( (string) $selected ) || (int) $selected < 1 ) { return self::error( 'Only administrators may select another account.', 403 ); }
			$user_id = (int) $selected;
		}
		return new WP_REST_Response( array( 'user_id' => $user_id, 'policy' => self::agent( $user_id ) ), 200 );
	}
	public static function save_agent( WP_REST_Request $request ) {
		if ( ! self::admin_permission() ) { return self::error( 'Administrator required.', 403 ); }
		$id = $request->get_param( 'user_id' ); $policy = self::normalize_agent( $request->get_param( 'policy' ) );
		if ( ! is_int( $id ) || $id < 1 || ! get_userdata( $id ) || ! $policy ) { return self::error( 'Supply an existing user ID and a valid agent policy.' ); }
		update_user_meta( $id, self::USER_META, $policy );
		if ( get_user_meta( $id, self::USER_META, true ) !== $policy ) { return self::error( 'Policy write unverified.', 503 ); }
		return new WP_REST_Response( array( 'user_id' => $id, 'policy' => $policy ), 200 );
	}
	private static function resource( WP_REST_Request $request ) {
		$kind = $request->get_param( 'kind' ); $identity = $request->get_param( 'identity' );
		if ( ! in_array( $kind, array( 'key', 'scope' ), true ) || ! is_string( $identity ) || '' === $identity || strlen( $identity ) > ( 'key' === $kind ? 255 : 128 ) || trim( $identity ) !== $identity || preg_match( '/[\x00-\x1f\x7f]/', $identity ) || ! preg_match( '//u', $identity )
			|| ( 'scope' === $kind && ! Botcreds_Memory_Archive::valid_scope( $identity ) ) ) { return null; }
		if ( 'key' === $kind ) { $entry = Botcreds_Memory_DB::entry_metadata( $identity ); if ( $entry ) { $identity = $entry['key']; } }
		return array( $kind, $identity );
	}
	public static function get_policy( WP_REST_Request $request ) {
		if ( ! self::admin_permission() ) { return self::error( 'Administrator required.', 403 ); }
		$resource = self::resource( $request ); if ( ! $resource ) { return self::error( 'Supply an exact key or scope identity.' ); }
		return new WP_REST_Response( array( 'kind' => $resource[0], 'identity' => $resource[1], 'policy' => self::policy( $resource[0], $resource[1] ) ), 200 );
	}
	public static function save_policy( WP_REST_Request $request ) {
		if ( ! self::admin_permission() ) { return self::error( 'Administrator required.', 403 ); }
		$resource = self::resource( $request ); $policy = self::normalize_policy( $request->get_param( 'policy' ) );
		if ( ! $resource || ! $policy || ( $policy['owner'] && ! get_userdata( $policy['owner'] ) ) ) { return self::error( 'Supply an exact resource and a valid visibility policy with an existing owner.' ); }
		foreach ( $policy['users'] as $id ) { if ( ! get_userdata( $id ) ) { return self::error( 'A restricted user does not exist.' ); } }
		$name = self::option_name( $resource[0], $resource[1] ); update_option( $name, $policy, false );
		if ( get_option( $name, null ) !== $policy ) { return self::error( 'Policy write unverified.', 503 ); }
		return self::get_policy( $request );
	}
	public static function context( WP_REST_Request $request ) {
		if ( ! self::reader_permission() ) { return self::error( 'Memory access required.', 403 ); }
		if ( null !== $request->get_param( 'user_id' ) || null !== $request->get_param( 'agent_id' ) ) { return self::error( 'Context is bound to the authenticated account.' ); }
		$agent = self::agent( get_current_user_id() ); $name = $request->get_param( 'loadout' ) ?? 'default';
		if ( ! is_string( $name ) || ! $agent || ! isset( $agent['loadouts'][ $name ] ) ) { return self::error( 'Assigned loadout not found.', 404 ); }
		$l = $agent['loadouts'][ $name ]; $entries = array(); $bytes = 0; $offset = 0; $truncated = false;
		do {
			$page = Botcreds_Memory_DB::list_entries( array( 'limit' => 100, 'offset' => $offset, 'order_key' => true ) );
			foreach ( $page['entries'] as $entry ) {
				if ( $l['keys'] && ! in_array( $entry['key'], $l['keys'], true ) ) { continue; }
				if ( $l['namespaces'] && ! self::namespace_matches( (string) $entry['namespace'], $l['namespaces'] ) ) { continue; }
				if ( $l['tags'] && ! array_intersect( $entry['tags'], $l['tags'] ) ) { continue; }
				$size = strlen( wp_json_encode( $entry ) );
				if ( count( $entries ) >= $l['limit'] || $bytes + $size > $l['max_bytes'] ) { $truncated = true; break 2; }
				$entries[] = $entry; $bytes += $size;
			}
			$offset += count( $page['entries'] );
		} while ( count( $page['entries'] ) === 100 );
		return new WP_REST_Response( array( 'user_id' => get_current_user_id(), 'loadout' => $name, 'entries' => $entries, 'count' => count( $entries ), 'entry_bytes' => $bytes, 'truncated' => $truncated, 'automatic_injection' => false ), 200 );
	}
}
