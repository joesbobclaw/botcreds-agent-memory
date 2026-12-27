<?php
/**
 * Namespace-based access control for BotCreds Agent Memory.
 *
 * Admins get full access. Nonadmins require an explicit full-store or prefix grant.
 * Unconfigured WordPress users have no memory access.
 *
 * @package BotCreds_Agent_Memory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles per-user namespace restrictions for memory keys.
 */
class Botcreds_Memory_Access_Control {

	/**
	 * User meta key for storing allowed prefixes.
	 */
	const META_KEY = 'botcreds_memory_allowed_prefixes';
	const MODE_KEY = 'botcreds_memory_access_mode';

	/** Existing nonempty prefix grants remain scoped; legacy blank/full is never inferred. */
	public static function get_access_mode( int $user_id = 0 ): string {
		$user_id = $user_id ?: get_current_user_id();
		if ( $user_id < 1 ) { return 'deny'; }
		if ( user_can( $user_id, 'manage_options' ) ) { return 'full'; }
		$mode = get_user_meta( $user_id, self::MODE_KEY, true );
		if ( '' === $mode ) {
			return self::get_allowed_prefixes( $user_id ) ? 'prefixes' : 'deny';
		}
		return in_array( $mode, array( 'deny', 'full', 'prefixes' ), true ) ? $mode : 'deny';
	}

	public static function can_use_api( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		$mode = self::get_access_mode( $user_id );
		return $mode === 'full' || ( $mode === 'prefixes' && (bool) self::get_allowed_prefixes( $user_id ) );
	}

	/**
	 * Check if the current user can access a given key.
	 *
	 * @param string $key     The memory key to check.
	 * @param int    $user_id Optional. User ID. Defaults to current user.
	 * @return bool True if access is allowed.
	 */
	public static function can_access_key( string $key, int $user_id = 0 ): bool {
		return self::base_key_access( $key, $user_id ) && ( ! class_exists( 'Botcreds_Memory_Agent_Scope', false ) || Botcreds_Memory_Agent_Scope::can_key( $key, $user_id ) );
	}

	/** Existing account grant; advanced policy can only narrow it. */
	public static function base_key_access( string $key, int $user_id = 0 ): bool {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		$mode = self::get_access_mode( $user_id );
		if ( $mode === 'full' ) { return true; }
		if ( $mode !== 'prefixes' ) { return false; }
		$prefixes = self::get_allowed_prefixes( $user_id );

		// Check if the key starts with any allowed prefix.
		foreach ( $prefixes as $prefix ) {
			if ( strpos( $key, $prefix ) === 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Filter an array of entries to only those the user can access.
	 *
	 * @param array $entries Array of entry arrays (must have 'key' field).
	 * @param int   $user_id Optional. User ID. Defaults to current user.
	 * @return array Filtered entries.
	 */
	public static function filter_entries( array $entries, int $user_id = 0 ): array {
		if ( class_exists( 'Botcreds_Memory_Agent_Scope', false ) ) {
			return array_values( array_filter( $entries, function ( $entry ) use ( $user_id ) { return self::can_access_entry( $entry, $user_id ); } ) );
		}
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		$mode = self::get_access_mode( $user_id );
		if ( $mode === 'full' ) { return $entries; }
		if ( $mode !== 'prefixes' ) { return array(); }
		$prefixes = self::get_allowed_prefixes( $user_id );

		return array_values(
			array_filter(
				$entries,
				function ( $entry ) use ( $prefixes ) {
					$key = $entry['key'] ?? '';
					foreach ( $prefixes as $prefix ) {
						if ( strpos( $key, $prefix ) === 0 ) {
							return true;
						}
					}
					return false;
				}
			)
		);
	}

	/** Full entry metadata must pass baseline and advanced policy before values leave storage. */
	public static function can_access_entry( array $entry, int $user_id = 0 ): bool {
		return self::base_key_access( $entry['key'] ?? '', $user_id ) && ( ! class_exists( 'Botcreds_Memory_Agent_Scope', false ) || Botcreds_Memory_Agent_Scope::can_entry( $entry, $user_id ) );
	}

	/**
	 * Get the allowed prefixes for a user.
	 *
	 * @param int $user_id The user ID.
	 * @return array Array of prefix strings.
	 */
	public static function get_allowed_prefixes( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::META_KEY, true );

		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}

		$lines = array_map( 'trim', explode( "\n", $raw ) );
		return array_values( array_filter( $lines, 'strlen' ) );
	}

	/**
	 * Render the access control fields on the user profile page.
	 *
	 * @param WP_User $user The user object being edited.
	 */
	public static function render_user_fields( WP_User $user ): void {
		// Only admins can manage access control.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$prefixes = get_user_meta( $user->ID, self::META_KEY, true );
		$mode = self::get_access_mode( $user->ID );
		?>
		<h3><?php esc_html_e( 'Agent Memory Access', 'botcreds-agent-memory' ); ?></h3>
		<?php wp_nonce_field( 'botcreds_memory_user_profile', 'botcreds_memory_user_nonce' ); ?>
		<p><?php esc_html_e( 'API-first memory for a personal owner or trusted collaborating participants. Full/prefix grants include reading, writing, overwriting, deleting and linking shared memory. Administrators remain unrestricted. Grants belong to the WordPress account, not an individual credential.', 'botcreds-agent-memory' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="botcreds_memory_access_mode"><?php esc_html_e( 'Memory API Access', 'botcreds-agent-memory' ); ?></label></th>
				<td>
					<?php if ( user_can( $user->ID, 'manage_options' ) ) : ?>
						<p><?php esc_html_e( 'Full access (administrator). Nonadmin grants cannot restrict administrators.', 'botcreds-agent-memory' ); ?></p>
					<?php else : ?>
						<select name="botcreds_memory_access_mode" id="botcreds_memory_access_mode">
							<option value="deny" <?php selected( $mode, 'deny' ); ?>><?php esc_html_e( 'No memory access (default)', 'botcreds-agent-memory' ); ?></option>
							<option value="full" <?php selected( $mode, 'full' ); ?>><?php esc_html_e( 'Full shared-store API access', 'botcreds-agent-memory' ); ?></option>
							<option value="prefixes" <?php selected( $mode, 'prefixes' ); ?>><?php esc_html_e( 'API access to listed prefixes only', 'botcreds-agent-memory' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Choose a grant deliberately. Merely having a WordPress account does not authorize memory access. Authorized nonadmins use the API; only administrators can browse memory in wp-admin.', 'botcreds-agent-memory' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>
					<label for="botcreds_memory_prefixes">
						<?php esc_html_e( 'Allowed Key Prefixes', 'botcreds-agent-memory' ); ?>
					</label>
				</th>
				<td>
					<textarea
						name="botcreds_memory_prefixes"
						id="botcreds_memory_prefixes"
						rows="5"
						cols="50"
						class="large-text"
					><?php echo esc_textarea( $prefixes ); ?></textarea>
					<p class="description">
						<?php esc_html_e(
							'One literal, case-sensitive prefix per line (for example qa-restricted/). Do not add *: wildcards are not supported. Use a trailing / for a namespace boundary. Used only with the listed-prefixes access mode. An empty list grants no access. Full-store access must be selected explicitly above.',
							'botcreds-agent-memory'
						); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Save the access control fields from the user profile page.
	 *
	 * @param int $user_id The user ID being saved.
	 */
	public static function save_user_fields( int $user_id ): void {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		if ( ! isset( $_POST['botcreds_memory_user_nonce'] ) ||
		     ! is_string( $_POST['botcreds_memory_user_nonce'] ) ||
		     ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['botcreds_memory_user_nonce'] ) ), 'botcreds_memory_user_profile' ) ) {
			return;
		}

		if ( ! isset( $_POST['botcreds_memory_prefixes'], $_POST['botcreds_memory_access_mode'] )
			|| ! is_string( $_POST['botcreds_memory_prefixes'] ) || ! is_string( $_POST['botcreds_memory_access_mode'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict enum allowlist below intentionally rejects rather than transforms malformed grants.
		$mode = wp_unslash( $_POST['botcreds_memory_access_mode'] );
		if ( ! in_array( $mode, array( 'deny', 'full', 'prefixes' ), true ) ) { return; }

		$prefixes = sanitize_textarea_field( wp_unslash( $_POST['botcreds_memory_prefixes'] ) );
		// Fail closed between writes: revocation happens before changing either grant component.
		update_user_meta( $user_id, self::MODE_KEY, 'deny' );
		if ( get_user_meta( $user_id, self::MODE_KEY, true ) !== 'deny' ) { return; }
		update_user_meta( $user_id, self::META_KEY, $prefixes );
		if ( get_user_meta( $user_id, self::META_KEY, true ) !== $prefixes ) { return; }
		update_user_meta( $user_id, self::MODE_KEY, $mode );
	}

	/**
	 * Get all users with configured access restrictions.
	 *
	 * @return array Array of user data with prefixes.
	 */
	public static function get_all_restricted_users(): array {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$users = get_users( array(
			'meta_key'     => self::META_KEY,
			'meta_compare' => '!=',
			'meta_value'   => '',
		) );
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		$result = array();
		foreach ( $users as $user ) {
			$result[] = array(
				'id'       => $user->ID,
				'login'    => $user->user_login,
				'email'    => $user->user_email,
				'prefixes' => self::get_allowed_prefixes( $user->ID ),
			);
		}

		return $result;
	}
}
