<?php
/** Native administrator controls for Agent Scope. No self-service grants. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Botcreds_Memory_Agent_Scope_Admin {
	public static function init(): void {
		// Register after the parent menu so WordPress assigns the correct page hook.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_botcreds_memory_agent_scope', array( __CLASS__, 'save' ) );
	}
	public static function menu(): void {
		add_submenu_page( 'botcreds-memory-entries', __( 'Agent Scope', 'botcreds-agent-memory' ), __( 'Agent Scope', 'botcreds-agent-memory' ), 'manage_options', 'botcreds-memory-agent-scope', array( __CLASS__, 'page' ) );
	}
	private static function guard(): void { if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Administrator access required.', 'botcreds-agent-memory' ), '', array( 'response' => 403 ) ); } }
	private static function post( string $key ): string {
		check_admin_referer( 'botcreds_memory_agent_scope', 'agent_scope_nonce' );
		if ( ! isset( $_POST[ $key ] ) ) { return ''; }
		if ( ! is_string( $_POST[ $key ] ) ) { wp_die( esc_html__( 'Invalid form field.', 'botcreds-agent-memory' ), '', array( 'response' => 400 ) ); }
		return sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
	}
	private static function lines( string $key ): array {
		return array_values( array_unique( array_filter( array_map( 'trim', explode( "\n", self::post( $key ) ) ), 'strlen' ) ) );
	}
	private static function number( string $key ): int { $value = self::post( $key ); return ctype_digit( $value ) ? (int) $value : 0; }
	private static function area( string $name, string $label, array $values ): void {
		echo '<p><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><br><textarea class="large-text" rows="3" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( implode( "\n", $values ) ) . '</textarea></p>';
	}
	private static function check( string $name, string $label, bool $value ): void {
		echo '<p><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( $value, true, false ) . '> ' . esc_html( $label ) . '</label></p>';
	}
	private static function users( string $name, int $selected, array $users ): void {
		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( $users as $user ) { echo '<option value="' . esc_attr( $user->ID ) . '" ' . selected( $selected, (int) $user->ID, false ) . '>' . esc_html( $user->user_login ) . ' (#' . esc_html( $user->ID ) . ')</option>'; }
		echo '</select>';
	}
	private static function start( string $operation ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="botcreds_memory_agent_scope"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '">';
		wp_nonce_field( 'botcreds_memory_agent_scope', 'agent_scope_nonce' );
	}
	public static function page(): void {
		self::guard();
		$users = get_users( array( 'orderby' => 'login', 'number' => 1000 ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation, never a policy change.
		$user_id = isset( $_GET['user_id'] ) && is_string( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : get_current_user_id();
		$kind = isset( $_GET['kind'] ) && is_string( $_GET['kind'] ) && 'scope' === $_GET['kind'] ? 'scope' : 'key';
		$identity = isset( $_GET['identity'] ) && is_string( $_GET['identity'] ) ? sanitize_text_field( wp_unslash( $_GET['identity'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! get_userdata( $user_id ) ) { wp_die( esc_html__( 'User not found.', 'botcreds-agent-memory' ), '', array( 'response' => 404 ) ); }
		$agent = Botcreds_Memory_Agent_Scope::agent( $user_id );
		if ( ! $agent ) { wp_die( esc_html__( 'Stored policy is invalid. Correct it through the administrator API before editing here.', 'botcreds-agent-memory' ), '', array( 'response' => 503 ) ); }
		echo '<div class="wrap"><h1>' . esc_html__( 'Agent Scope', 'botcreds-agent-memory' ) . '</h1><p>' . esc_html__( 'These rules narrow existing Memory API grants; they never grant access by themselves. Administrators remain unrestricted. Agents are identified by their WordPress account, not the author name in a memory.', 'botcreds-agent-memory' ) . '</p>';
		echo '<h2>' . esc_html__( 'Agent read policy and context', 'botcreds-agent-memory' ) . '</h2><form method="get"><input type="hidden" name="page" value="botcreds-memory-agent-scope">';
		self::users( 'user_id', $user_id, $users ); submit_button( __( 'Choose agent', 'botcreds-agent-memory' ), 'secondary', '', false ); echo '</form>';
		self::start( 'agent' ); echo '<input type="hidden" name="user_id" value="' . esc_attr( $user_id ) . '">';
		self::check( 'namespace_filter', __( 'Restrict reads to these namespaces and their descendants', 'botcreds-agent-memory' ), null !== $agent['namespaces'] );
		self::area( 'namespaces', __( 'Allowed namespaces — one per line; enabled with no values denies all', 'botcreds-agent-memory' ), $agent['namespaces'] ?? array() );
		self::check( 'tag_filter', __( 'Require at least one allowed tag', 'botcreds-agent-memory' ), null !== $agent['tags'] );
		self::area( 'tags', __( 'Allowed tags — one per line; enabled with no values denies all', 'botcreds-agent-memory' ), $agent['tags'] ?? array() );
		self::area( 'teams', __( 'Assigned team labels — one literal label per line', 'botcreds-agent-memory' ), $agent['teams'] );
		$l = $agent['loadouts']['default'] ?? array( 'keys' => array(), 'namespaces' => array(), 'tags' => array(), 'all_authorized' => false, 'limit' => 20, 'max_bytes' => 32768 );
		echo '<h3>' . esc_html__( 'Default context loadout', 'botcreds-agent-memory' ) . '</h3><p>' . esc_html__( 'Context is selected again when requested. Hidden records stay hidden; this does not inject history into a chat automatically. Other API-defined loadouts are preserved.', 'botcreds-agent-memory' ) . '</p>';
		self::check( 'loadout_enabled', __( 'Enable the default loadout', 'botcreds-agent-memory' ), isset( $agent['loadouts']['default'] ) );
		self::check( 'all_authorized', __( 'Select all authorized entries (leave the selectors below empty)', 'botcreds-agent-memory' ), $l['all_authorized'] );
		self::area( 'context_keys', __( 'Exact memory keys — one per line', 'botcreds-agent-memory' ), $l['keys'] );
		self::area( 'context_namespaces', __( 'Context namespaces — one per line', 'botcreds-agent-memory' ), $l['namespaces'] );
		self::area( 'context_tags', __( 'Context tags — one per line', 'botcreds-agent-memory' ), $l['tags'] );
		echo '<p><label>' . esc_html__( 'Maximum entries', 'botcreds-agent-memory' ) . ' <input type="number" name="context_limit" min="1" max="100" value="' . esc_attr( $l['limit'] ) . '"></label></p><p><label>' . esc_html__( 'Entry data budget in bytes', 'botcreds-agent-memory' ) . ' <input type="number" name="context_bytes" min="1024" max="262144" value="' . esc_attr( $l['max_bytes'] ) . '"></label></p>';
		submit_button( __( 'Save agent policy', 'botcreds-agent-memory' ) ); echo '</form><hr>';
		echo '<h2>' . esc_html__( 'Memory and archive visibility', 'botcreds-agent-memory' ) . '</h2><p>' . esc_html__( 'Shared means current grant holders, not the public. Private means owner only; team adds matching team members; restricted adds only the listed users. Source-scope restrictions follow derived memory.', 'botcreds-agent-memory' ) . '</p><form method="get"><input type="hidden" name="page" value="botcreds-memory-agent-scope"><input type="hidden" name="user_id" value="' . esc_attr( $user_id ) . '"><select name="kind"><option value="key" ' . selected( $kind, 'key', false ) . '>' . esc_html__( 'Memory key', 'botcreds-agent-memory' ) . '</option><option value="scope" ' . selected( $kind, 'scope', false ) . '>' . esc_html__( 'Archive scope', 'botcreds-agent-memory' ) . '</option></select> <input type="text" name="identity" class="regular-text" value="' . esc_attr( $identity ) . '">';
		submit_button( __( 'Inspect visibility', 'botcreds-agent-memory' ), 'secondary', '', false ); echo '</form>';
		if ( '' !== $identity ) {
			$r = new WP_REST_Request( 'GET' ); $r->set_param( 'kind', $kind ); $r->set_param( 'identity', $identity ); $result = Botcreds_Memory_Agent_Scope::get_policy( $r );
			if ( is_wp_error( $result ) || ! $result->get_data()['policy'] ) { echo '<p>' . esc_html__( 'No valid policy could be loaded. Check the exact resource identity.', 'botcreds-agent-memory' ) . '</p>'; }
			else {
				$d = $result->get_data(); $p = $d['policy']; self::start( 'visibility' );
				echo '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="identity" value="' . esc_attr( $d['identity'] ) . '"><label>' . esc_html__( 'Visibility', 'botcreds-agent-memory' ) . ' <select name="visibility">';
				foreach ( array( 'shared', 'private', 'team', 'restricted' ) as $v ) { echo '<option value="' . esc_attr( $v ) . '" ' . selected( $p['visibility'], $v, false ) . '>' . esc_html( ucfirst( $v ) ) . '</option>'; }
				echo '</select></label><p>' . esc_html__( 'Owner', 'botcreds-agent-memory' ) . ' '; self::users( 'owner', $p['owner'] ?: $user_id, $users ); echo '</p>';
				self::area( 'visibility_teams', __( 'Allowed team labels — used by team visibility', 'botcreds-agent-memory' ), $p['teams'] );
				self::area( 'visibility_users', __( 'Allowed WordPress user IDs — used by restricted visibility', 'botcreds-agent-memory' ), array_map( 'strval', $p['users'] ) );
				echo '<p><label>' . esc_html__( 'Archive taxonomy namespace (empty uses the scope name)', 'botcreds-agent-memory' ) . ' <input class="regular-text" name="taxonomy_namespace" value="' . esc_attr( $p['namespace'] ) . '"></label></p>';
				self::area( 'taxonomy_tags', __( 'Archive taxonomy tags — memory keys use their own entry labels', 'botcreds-agent-memory' ), $p['tags'] );
				submit_button( __( 'Save visibility', 'botcreds-agent-memory' ) ); echo '</form>';
			}
		}
		echo '</div>';
	}
	public static function save(): void {
		self::guard(); check_admin_referer( 'botcreds_memory_agent_scope', 'agent_scope_nonce' );
		$operation = self::post( 'operation' ); $r = new WP_REST_Request( 'POST' );
		if ( 'agent' === $operation ) {
			$id = self::number( 'user_id' ); $p = Botcreds_Memory_Agent_Scope::agent( $id );
			if ( ! $p ) { wp_die( esc_html__( 'Stored agent policy is invalid.', 'botcreds-agent-memory' ), '', array( 'response' => 400 ) ); }
			$p['namespaces'] = '1' === self::post( 'namespace_filter' ) ? self::lines( 'namespaces' ) : null;
			$p['tags'] = '1' === self::post( 'tag_filter' ) ? self::lines( 'tags' ) : null; $p['teams'] = self::lines( 'teams' );
			if ( '1' === self::post( 'loadout_enabled' ) ) { $p['loadouts']['default'] = array( 'keys' => self::lines( 'context_keys' ), 'namespaces' => self::lines( 'context_namespaces' ), 'tags' => self::lines( 'context_tags' ), 'all_authorized' => '1' === self::post( 'all_authorized' ), 'limit' => self::number( 'context_limit' ), 'max_bytes' => self::number( 'context_bytes' ) ); }
			else { unset( $p['loadouts']['default'] ); }
			$r->set_param( 'user_id', $id ); $r->set_param( 'policy', $p ); $result = Botcreds_Memory_Agent_Scope::save_agent( $r );
		} elseif ( 'visibility' === $operation ) {
			$ids = self::lines( 'visibility_users' ); foreach ( $ids as $id ) { if ( ! ctype_digit( $id ) || (int) $id < 1 ) { wp_die( esc_html__( 'Use positive WordPress user IDs.', 'botcreds-agent-memory' ), '', array( 'response' => 400 ) ); } }
			$r->set_param( 'kind', self::post( 'kind' ) ); $r->set_param( 'identity', self::post( 'identity' ) );
			$r->set_param( 'policy', array( 'visibility' => self::post( 'visibility' ), 'owner' => self::number( 'owner' ), 'teams' => self::lines( 'visibility_teams' ), 'users' => array_map( 'intval', $ids ), 'namespace' => self::post( 'taxonomy_namespace' ), 'tags' => self::lines( 'taxonomy_tags' ) ) );
			$result = Botcreds_Memory_Agent_Scope::save_policy( $r );
		} else { wp_die( esc_html__( 'Unknown operation.', 'botcreds-agent-memory' ), '', array( 'response' => 400 ) ); }
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => (int) ( $result->get_error_data()['status'] ?? 400 ) ) ); }
		wp_safe_redirect( admin_url( 'admin.php?page=botcreds-memory-agent-scope' ) ); exit;
	}
}
