<?php
/**
 * Admin settings page for BotCreds Agent Memory.
 *
 * Provides:
 * - Entries browser (WP_List_Table)
 * - Settings (OpenAI key, model, backfill)
 * - Access control overview
 *
 * @package BotCreds_Agent_Memory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin menu registration, settings fields, and page rendering.
 */
class Botcreds_Memory_Settings {

	/**
	 * Register admin menus.
	 */
	public static function add_menus(): void {
		// Top-level menu.
		add_menu_page(
			__( 'Agent Memory', 'botcreds-agent-memory' ),
			__( 'Agent Memory', 'botcreds-agent-memory' ),
			'manage_options',
			'botcreds-memory-entries',
			array( __CLASS__, 'render_entries_page' ),
			'dashicons-database',
			80
		);

		// Entries submenu (same as top-level).
		add_submenu_page(
			'botcreds-memory-entries',
			__( 'Entries', 'botcreds-agent-memory' ),
			__( 'Entries', 'botcreds-agent-memory' ),
			'manage_options',
			'botcreds-memory-entries',
			array( __CLASS__, 'render_entries_page' )
		);

		// Settings submenu.
		add_submenu_page(
			'botcreds-memory-entries',
			__( 'Settings', 'botcreds-agent-memory' ),
			__( 'Settings', 'botcreds-agent-memory' ),
			'manage_options',
			'botcreds-memory-settings',
			array( __CLASS__, 'render_settings_page' )
		);

		// Access Control submenu.
		add_submenu_page(
			'botcreds-memory-entries',
			__( 'Access Control', 'botcreds-agent-memory' ),
			__( 'Access Control', 'botcreds-agent-memory' ),
			'manage_options',
			'botcreds-memory-access',
			array( __CLASS__, 'render_access_page' )
		);

		// Setup Guide submenu.
		add_submenu_page(
			'botcreds-memory-entries',
			__( 'Setup Guide', 'botcreds-agent-memory' ),
			__( 'Setup Guide', 'botcreds-agent-memory' ),
			'manage_options',
			'botcreds-memory-setup',
			array( __CLASS__, 'render_setup_page' )
		);
	}

	/**
	 * Register plugin settings.
	 */
	public static function register_settings(): void {
		// These two calls are safe on any hook (rest_api_init, admin_init).
		register_setting( 'botcreds_memory_settings', 'botcreds_memory_hardened', array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'default'           => 0,
			'show_in_rest'      => false,
		) );

		register_setting( 'botcreds_memory_settings', 'botcreds_memory_openai_key', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
			'show_in_rest'      => true,
		) );

		register_setting( 'botcreds_memory_settings', 'botcreds_memory_embedding_model', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => Botcreds_Memory_Embeddings::MODEL,
			'show_in_rest'      => true,
		) );

		// Admin-only Settings API functions — skip on REST requests.
		if ( ! is_admin() ) {
			return;
		}

		add_settings_section(
			'botcreds_memory_hardening_section',
			__( 'Site Hardening', 'botcreds-agent-memory' ),
			function () {
				echo '<p>' . esc_html__( 'Hardening locks this site down to API-only mode. Only enable this if WordPress is dedicated exclusively to agent memory — it will block all front-end traffic with a 403 for unauthenticated visitors.', 'botcreds-agent-memory' ) . '</p>';
			},
			'botcreds-memory-settings'
		);

		add_settings_field(
			'botcreds_memory_hardened',
			__( 'Enable Hardening', 'botcreds-agent-memory' ),
			array( __CLASS__, 'render_hardening_field' ),
			'botcreds-memory-settings',
			'botcreds_memory_hardening_section'
		);

		add_settings_section(
			'botcreds_memory_vector_section',
			__( 'Vector Mode (Semantic Search)', 'botcreds-agent-memory' ),
			function () {
				echo '<p>' . esc_html__( 'Configure an OpenAI API key to enable semantic vector search. Without a key, the plugin operates in KV (key-value) mode with text-based search.', 'botcreds-agent-memory' ) . '</p>';
			},
			'botcreds-memory-settings'
		);

		add_settings_field(
			'botcreds_memory_openai_key',
			__( 'OpenAI API Key', 'botcreds-agent-memory' ),
			array( __CLASS__, 'render_openai_key_field' ),
			'botcreds-memory-settings',
			'botcreds_memory_vector_section'
		);

		add_settings_field(
			'botcreds_memory_embedding_model',
			__( 'Embedding Model', 'botcreds-agent-memory' ),
			array( __CLASS__, 'render_model_field' ),
			'botcreds-memory-settings',
			'botcreds_memory_vector_section'
		);

		// Never let a valid nonce substitute for an administrator capability check.
		if ( current_user_can( 'manage_options' ) && isset( $_POST['botcreds_memory_backfill'] )
			&& check_admin_referer( 'botcreds_memory_backfill_action' ) ) {
			$action = sanitize_key( wp_unslash( $_POST['botcreds_memory_backfill'] ) );
			if ( in_array( $action, array( 'run', 'retry', 'start' ), true ) ) {
				$result = $action === 'run' ? Botcreds_Memory_Backfill::run() : Botcreds_Memory_Backfill::start( $action === 'retry' );
				$notice = $result['message'] ?? $result['error'] ?? ( 'Backfill state: ' . str_replace( '_', ' ', $result['phase'] ?? 'waiting' ) . '.' );
				if ( ! empty( $result['last_error'] ) ) {
					$notice .= ' ' . $result['last_error'];
				}
				add_settings_error( 'botcreds_memory_settings', 'backfill_action', $notice,
					! empty( $result['busy'] ) || ! empty( $result['error'] ) || ! empty( $result['paused'] ) ? 'error' : 'success' );
			}
		}

	}

	/**
	 * Render the hardening toggle field.
	 */
	public static function render_hardening_field(): void {
		$enabled = (bool) get_option( 'botcreds_memory_hardened', 0 );
		?>
		<label>
			<input
				type="checkbox"
				name="botcreds_memory_hardened"
				id="botcreds_memory_hardened"
				value="1"
				<?php checked( $enabled ); ?>
			/>
			<?php esc_html_e( 'Lock site to API-only mode', 'botcreds-agent-memory' ); ?>
		</label>
		<p class="description" style="color:#d63638;font-weight:600;">
			<?php esc_html_e( '⚠ Warning: enabling this will 403 all front-end traffic for unauthenticated visitors. Only use on a dedicated agent-memory backend site.', 'botcreds-agent-memory' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'When enabled: blocks front-end, strips /users REST endpoints, disables XML-RPC, forces noindex, and adds security headers.', 'botcreds-agent-memory' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the OpenAI API key field.
	 */
	public static function render_openai_key_field(): void {
		$value = get_option( 'botcreds_memory_openai_key', '' );
		$masked = ! empty( $value ) ? str_repeat( '•', 20 ) . substr( $value, -4 ) : '';
		?>
		<input
			type="password"
			name="botcreds_memory_openai_key"
			id="botcreds_memory_openai_key"
			value="<?php echo esc_attr( $value ); ?>"
			class="regular-text"
			placeholder="sk-..."
			autocomplete="off"
		/>
		<?php if ( ! empty( $value ) ) : ?>
			<p class="description">
				<?php echo esc_html( sprintf(
					/* translators: %s: masked API key */
					__( 'Current key: %s', 'botcreds-agent-memory' ),
					$masked
				) ); ?>
			</p>
		<?php endif; ?>
		<p class="description">
			<?php esc_html_e( 'Enter your OpenAI API key to enable vector mode (semantic search via embeddings).', 'botcreds-agent-memory' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the embedding model dropdown.
	 */
	public static function render_model_field(): void {
		$value = get_option( 'botcreds_memory_embedding_model', Botcreds_Memory_Embeddings::MODEL );
		$models = array(
			'text-embedding-3-small' => 'text-embedding-3-small (1536 dims, recommended)',
			'text-embedding-3-large' => 'text-embedding-3-large (3072 dims)',
			'text-embedding-ada-002' => 'text-embedding-ada-002 (1536 dims, legacy)',
		);
		?>
		<select name="botcreds_memory_embedding_model" id="botcreds_memory_embedding_model">
			<?php foreach ( $models as $model_id => $label ) : ?>
				<option value="<?php echo esc_attr( $model_id ); ?>" <?php selected( $value, $model_id ); ?>>
					<?php echo esc_html( $label ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Render the Entries admin page.
	 */
	public static function render_entries_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Administrator permission is required.', 'botcreds-agent-memory' ), '', array( 'response' => 403 ) );
		}
		$entries_data = Botcreds_Memory_DB::list_entries( array(
			'limit'           => 50,
			'offset'          => isset( $_GET['paged'] ) ? ( max( 1, (int) $_GET['paged'] ) - 1 ) * 50 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'include_expired' => true,
		) );
		?>
		<div class="wrap botcreds-memory-wrap">
			<h1><?php esc_html_e( 'Agent Memory Entries', 'botcreds-agent-memory' ); ?></h1>

			<p class="description">
				<?php echo esc_html( sprintf(
					/* translators: %d: total entry count */
					__( '%d total entries', 'botcreds-agent-memory' ),
					$entries_data['total']
				) ); ?>
				<?php if ( Botcreds_Memory_Embeddings::is_enabled() ) : ?>
					&bull;
					<?php echo esc_html( sprintf(
						/* translators: 1: number of entries with embeddings, 2: total entries */
						__( '%1$d/%2$d with embeddings', 'botcreds-agent-memory' ),
						Botcreds_Memory_DB::count_embedded(),
						$entries_data['total']
					) ); ?>
				<?php endif; ?>
			</p>

			<p class="description"><?php esc_html_e( 'Upgrade note: previously configured nonempty prefix grants remain restricted to those prefixes. Nonadmin accounts that relied on blank prefixes for full access must be explicitly granted access by an administrator. Application passwords for one account share its grant.', 'botcreds-agent-memory' ); ?></p>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th class="column-id" style="width: 50px;"><?php esc_html_e( 'ID', 'botcreds-agent-memory' ); ?></th>
						<th class="column-key"><?php esc_html_e( 'Key', 'botcreds-agent-memory' ); ?></th>
						<th class="column-value"><?php esc_html_e( 'Value', 'botcreds-agent-memory' ); ?></th>
						<th class="column-tags" style="width: 150px;"><?php esc_html_e( 'Tags', 'botcreds-agent-memory' ); ?></th>
						<th class="column-author" style="width: 100px;"><?php esc_html_e( 'Author', 'botcreds-agent-memory' ); ?></th>
						<th class="column-updated" style="width: 160px;"><?php esc_html_e( 'Updated', 'botcreds-agent-memory' ); ?></th>
						<th class="column-embedding" style="width: 70px;"><?php esc_html_e( 'Vector', 'botcreds-agent-memory' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $entries_data['entries'] ) ) : ?>
						<tr>
							<td colspan="7"><?php esc_html_e( 'No entries found.', 'botcreds-agent-memory' ); ?></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $entries_data['entries'] as $entry ) : ?>
							<tr>
								<td><?php echo esc_html( $entry['id'] ); ?></td>
								<td><code><?php echo esc_html( $entry['key'] ); ?></code></td>
								<td class="botcreds-value-cell"><?php echo esc_html( wp_trim_words( $entry['value'], 20, '…' ) ); ?></td>
								<td>
									<?php foreach ( $entry['tags'] as $tag ) : ?>
										<span class="botcreds-tag"><?php echo esc_html( $tag ); ?></span>
									<?php endforeach; ?>
								</td>
								<td><?php echo esc_html( $entry['author'] ); ?></td>
								<td><?php echo esc_html( $entry['updated_at'] ); ?></td>
								<td>
									<?php
									// Check if entry has embedding by looking at DB directly.
									global $wpdb;
									$emb_table = $wpdb->prefix . 'botcreds_memory';
									// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
									$emb_sql = $wpdb->prepare( "SELECT embedding IS NOT NULL FROM `{$emb_table}` WHERE id = %d", $entry['id'] );
									// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
									$has_embedding = $wpdb->get_var( $emb_sql );
									echo $has_embedding ? '✓' : '—';
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php
			// Simple pagination.
			$total_pages = ceil( $entries_data['total'] / 50 );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$current     = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
			if ( $total_pages > 1 ) :
				?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<?php for ( $i = 1; $i <= $total_pages; $i++ ) : ?>
							<?php if ( $i === $current ) : ?>
								<span class="tablenav-pages-navspan button disabled"><?php echo esc_html( $i ); ?></span>
							<?php else : ?>
								<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $i ) ); ?>"><?php echo esc_html( $i ); ?></a>
							<?php endif; ?>
						<?php endfor; ?>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the Settings admin page.
	 */
	public static function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Administrator permission is required.', 'botcreds-agent-memory' ), '', array( 'response' => 403 ) );
		}
		$total    = Botcreds_Memory_DB::count_entries();
		$embedded = Botcreds_Memory_DB::count_embedded();
		$pending  = $total - $embedded;
		?>
		<div class="wrap botcreds-memory-wrap">
			<h1><?php esc_html_e( 'Agent Memory Settings', 'botcreds-agent-memory' ); ?></h1>

			<form method="post" action="options.php">
				<?php
				settings_fields( 'botcreds_memory_settings' );
				do_settings_sections( 'botcreds-memory-settings' );
				submit_button();
				?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Embedding Backfill', 'botcreds-agent-memory' ); ?></h2>

			<?php $backfill = Botcreds_Memory_Backfill::status(); ?>
			<p><?php echo esc_html( sprintf( 'State: %s. Failed: %d. Last activity: %s. Next background run: %s.',
				str_replace( '_', ' ', $backfill['phase'] ), $backfill['failed'],
				$backfill['last_activity'] ? wp_date( 'Y-m-d H:i:s', $backfill['last_activity'] ) : 'Never',
				$backfill['next_scheduled'] ? wp_date( 'Y-m-d H:i:s', $backfill['next_scheduled'] ) : 'Not scheduled' ) ); ?></p>
			<?php if ( $backfill['last_error'] ) : ?><p><?php echo esc_html( $backfill['last_error'] ); ?></p><?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( 'botcreds_memory_backfill_action' ); ?>
				<button type="submit" name="botcreds_memory_backfill" value="run" class="button">Run batch now</button>
				<button type="submit" name="botcreds_memory_backfill" value="retry" class="button">Retry failed / resume after fixing credentials</button>
			</form>

			<?php if ( ! Botcreds_Memory_Embeddings::is_enabled() ) : ?>
				<p class="description">
					<?php esc_html_e( 'Configure an OpenAI API key above to enable embedding backfill.', 'botcreds-agent-memory' ); ?>
				</p>
			<?php else : ?>
				<p>
					<?php echo esc_html( sprintf(
						/* translators: %d: embedded count, %d: total count, %d: pending count */
						__( 'Embeddings: %1$d/%2$d entries have embeddings. %3$d pending.', 'botcreds-agent-memory' ),
						$embedded,
						$total,
						$pending
					) ); ?>
				</p>

				<?php if ( $pending > 0 ) : ?>
					<form method="post">
						<?php wp_nonce_field( 'botcreds_memory_backfill_action' ); ?>
						<p>
							<button type="submit" name="botcreds_memory_backfill" value="start" class="button button-secondary">
								<?php echo esc_html( sprintf(
									/* translators: %d: number of entries to backfill */
									__( 'Backfill %d Entries', 'botcreds-agent-memory' ),
									$pending
								) ); ?>
							</button>
						</p>
						<p class="description">
							<?php esc_html_e( 'Processes at most two API requests per batch. Temporary failures retry with backoff; exhausted failures require Retry failed. Run batch now bypasses cron spawning.', 'botcreds-agent-memory' ); ?>
						</p>
					</form>
				<?php else : ?>
					<p class="description">
						<?php esc_html_e( 'All entries have embeddings. Nothing to backfill.', 'botcreds-agent-memory' ); ?>
					</p>
				<?php endif; ?>
			<?php endif; ?>

			<hr />

			<h2><?php esc_html_e( 'Plugin Info', 'botcreds-agent-memory' ); ?></h2>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Version', 'botcreds-agent-memory' ); ?></th>
					<td><?php echo esc_html( BOTCREDS_MEMORY_VERSION ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Total Entries', 'botcreds-agent-memory' ); ?></th>
					<td><?php echo esc_html( $total ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Security Hardening', 'botcreds-agent-memory' ); ?></th>
					<td><?php echo Botcreds_Memory_Hardening::is_enabled() ? esc_html__( 'Enabled', 'botcreds-agent-memory' ) : esc_html__( 'Disabled', 'botcreds-agent-memory' ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Vector Mode', 'botcreds-agent-memory' ); ?></th>
					<td><?php echo Botcreds_Memory_Embeddings::is_enabled() ? esc_html__( 'Enabled', 'botcreds-agent-memory' ) : esc_html__( 'Disabled', 'botcreds-agent-memory' ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'REST API Base', 'botcreds-agent-memory' ); ?></th>
					<td><code>/wp-json/botcreds-memory/v1/</code></td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the Access Control admin page.
	 */
	public static function render_access_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Administrator permission is required.', 'botcreds-agent-memory' ), '', array( 'response' => 403 ) );
		}
		$all_users        = get_users( array( 'fields' => array( 'ID', 'user_login', 'user_email' ) ) );
		?>
		<div class="wrap botcreds-memory-wrap">
			<h1><?php esc_html_e( 'Agent Memory Access Control', 'botcreds-agent-memory' ); ?></h1>

			<p class="description">
				<?php esc_html_e( 'API-first memory for a personal owner or trusted shared participants. Administrators can browse and manage the full store. Other accounts need an explicit full-store or listed-prefix API grant; unconfigured accounts have no memory access. Shared grants include overwriting and deleting memories.', 'botcreds-agent-memory' ); ?>
			</p>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th style="width: 150px;"><?php esc_html_e( 'User', 'botcreds-agent-memory' ); ?></th>
						<th style="width: 200px;"><?php esc_html_e( 'Email', 'botcreds-agent-memory' ); ?></th>
						<th><?php esc_html_e( 'Role', 'botcreds-agent-memory' ); ?></th>
						<th><?php esc_html_e( 'Memory API Grant', 'botcreds-agent-memory' ); ?></th>
						<th style="width: 100px;"><?php esc_html_e( 'Action', 'botcreds-agent-memory' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $all_users as $user ) : ?>
						<?php
						$user_obj  = get_userdata( $user->ID );
						$prefixes  = Botcreds_Memory_Access_Control::get_allowed_prefixes( $user->ID );
						$is_admin  = user_can( $user->ID, 'manage_options' );
						$mode = Botcreds_Memory_Access_Control::get_access_mode( $user->ID );
						$edit_url  = get_edit_user_link( $user->ID ) . '#botcreds_memory_prefixes';
						?>
						<tr>
							<td><strong><?php echo esc_html( $user->user_login ); ?></strong></td>
							<td><?php echo esc_html( $user->user_email ); ?></td>
							<td>
								<?php
								if ( $user_obj ) {
									echo esc_html( implode( ', ', $user_obj->roles ) );
								}
								?>
							</td>
							<td>
								<?php if ( $is_admin ) : ?>
									<em><?php esc_html_e( 'Full access (admin)', 'botcreds-agent-memory' ); ?></em>
								<?php elseif ( $mode === 'deny' || ( $mode === 'prefixes' && empty( $prefixes ) ) ) : ?>
									<em><?php esc_html_e( 'No memory access', 'botcreds-agent-memory' ); ?></em>
								<?php elseif ( $mode === 'full' ) : ?>
									<em><?php esc_html_e( 'Full shared-store API access (explicit grant)', 'botcreds-agent-memory' ); ?></em>
								<?php else : ?>
									<?php foreach ( $prefixes as $prefix ) : ?>
										<code><?php echo esc_html( $prefix ); ?></code><br />
									<?php endforeach; ?>
								<?php endif; ?>
							</td>
							<td>
								<a href="<?php echo esc_url( $edit_url ); ?>" class="button button-small">
									<?php esc_html_e( 'Edit', 'botcreds-agent-memory' ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the Setup Guide admin page.
	 * Shows per-harness connection instructions with copy-paste config.
	 */
	public static function render_setup_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Administrator permission is required.', 'botcreds-agent-memory' ), '', array( 'response' => 403 ) );
		}
		$site_url = rtrim( site_url(), '/' );
		$rest_base = $site_url . '/wp-json/botcreds-memory/v1';
		$mcp_url = $rest_base . '/mcp';
		$profile_url = admin_url( 'users.php' );
		$codex_js_url = plugins_url( 'assets/codex/memory-tools.js', BOTCREDS_MEMORY_FILE );
		$codex_py_url = plugins_url( 'assets/codex/memory-tools.py', BOTCREDS_MEMORY_FILE );
		$codex_agents_url = plugins_url( 'assets/codex/AGENTS.md', BOTCREDS_MEMORY_FILE );

		// Check if a specific harness is highlighted via query param.
		$highlight = isset( $_GET['harness'] ) ? sanitize_text_field( wp_unslash( $_GET['harness'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap botcreds-memory-wrap">
			<h1><?php esc_html_e( 'Agent Setup Guide', 'botcreds-agent-memory' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Connect agent clients using a deliberately authorized WordPress account. For a nonadmin participant, first open Users → Edit User → Agent Memory Access and choose Full shared-store API access or listed prefixes. Unconfigured users cannot use the memory API. Only administrators can browse raw memory in wp-admin. All application passwords for an account share its memory grant. Each section below has connection config.', 'botcreds-agent-memory' ); ?>
			</p>

			<p>
				<a href="<?php echo esc_url( $profile_url ); ?>" class="button button-secondary" target="_blank">
					<?php esc_html_e( 'Choose Participant Account', 'botcreds-agent-memory' ); ?>
				</a>
				<span class="description">
					<?php esc_html_e( '→ Edit the intended participant, grant memory access, then create an Application Password for that account.', 'botcreds-agent-memory' ); ?>
				</span>
			</p>

			<!-- OpenClaw -->
			<div class="botcreds-setup-section" id="harness-openclaw" <?php echo $highlight === 'openclaw' ? 'style="border-left:4px solid #2271b1;padding-left:12px;"' : ''; ?>>
				<h2 dashicons-admin-generic"><?php esc_html_e( 'OpenClaw', 'botcreds-agent-memory' ); ?></h2>
				<p><?php esc_html_e( 'Add agent-memory as a plugin entry in your OpenClaw gateway config:', 'botcreds-agent-memory' ); ?></p>
				<pre class="botcreds-copy-block"><code>{
  "plugins": {
    "entries": {
      "agent-memory": {
        "enabled": true,
        "config": {
          "siteUrl": "<?php echo esc_html( $site_url ); ?>",
          "username": "YOUR_WP_USERNAME",
          "appPassword": "YOUR_APP_PASSWORD"
        }
      }
    }
  }
}</code></pre>
				<p class="description">
					<?php esc_html_e( 'REST API base:', 'botcreds-agent-memory' ); ?> <code><?php echo esc_html( $rest_base ); ?></code>
				</p>
			</div>

			<hr />

			<!-- Claude Desktop -->
			<div class="botcreds-setup-section" id="harness-claude-desktop" <?php echo $highlight === 'claude-desktop' ? 'style="border-left:4px solid #2271b1;padding-left:12px;"' : ''; ?>>
				<h2><?php esc_html_e( 'Claude Desktop (MCP)', 'botcreds-agent-memory' ); ?></h2>
				<p><?php esc_html_e( 'Add this to your Claude Desktop config (claude_desktop_config.json):', 'botcreds-agent-memory' ); ?></p>
				<pre class="botcreds-copy-block"><code>{
  "mcpServers": {
    "agent-memory": {
      "command": "npx",
      "args": [
        "-y",
        "mcp-remote",
        "<?php echo esc_html( $mcp_url ); ?>",
        "--header",
        "Authorization:Basic BASE64_ENCODED_CREDENTIALS"
      ]
    }
  }
}</code></pre>
				<p class="description">
					<?php esc_html_e( 'Encode your credentials as base64:', 'botcreds-agent-memory' ); ?>
					<code>echo -n 'USERNAME:APP_PASSWORD' | base64</code>
				</p>
			</div>

			<hr />

			<!-- Claude Code -->
			<div class="botcreds-setup-section" id="harness-claude-code" <?php echo $highlight === 'claude-code' ? 'style="border-left:4px solid #2271b1;padding-left:12px;"' : ''; ?>>
				<h2><?php esc_html_e( 'Claude Code / Codex', 'botcreds-agent-memory' ); ?></h2>
				<p><?php esc_html_e( 'Use the bundled tool adapters for direct REST API access (no MCP proxy needed):', 'botcreds-agent-memory' ); ?></p>
				<p>
					<strong><?php esc_html_e( 'JavaScript (Node 18+):', 'botcreds-agent-memory' ); ?></strong>
					<a href="<?php echo esc_url( $codex_js_url ); ?>" download>memory-tools.js</a>
				</p>
				<p>
					<strong><?php esc_html_e( 'Python (stdlib only):', 'botcreds-agent-memory' ); ?></strong>
					<a href="<?php echo esc_url( $codex_py_url ); ?>" download>memory-tools.py</a>
				</p>
				<p>
					<strong><?php esc_html_e( 'AGENTS.md drop-in snippet:', 'botcreds-agent-memory' ); ?></strong>
					<a href="<?php echo esc_url( $codex_agents_url ); ?>" download>AGENTS.md</a>
				</p>
				<p class="description">
					<?php esc_html_e( 'Set these environment variables:', 'botcreds-agent-memory' ); ?>
				</p>
				<pre class="botcreds-copy-block"><code>BOTCREDS_MEMORY_URL=<?php echo esc_html( $rest_base ); ?>
BOTCREDS_MEMORY_USER=YOUR_WP_USERNAME
BOTCREDS_MEMORY_PASS=YOUR_APP_PASSWORD</code></pre>
			</div>

			<hr />

			<!-- ChatGPT -->
			<div class="botcreds-setup-section" id="harness-chatgpt" <?php echo $highlight === 'chatgpt' ? 'style="border-left:4px solid #2271b1;padding-left:12px;"' : ''; ?>>
				<h2><?php esc_html_e( 'ChatGPT (Custom GPT)', 'botcreds-agent-memory' ); ?></h2>
				<p><?php esc_html_e( 'Create a Custom GPT with a GPT Action pointing at the REST API:', 'botcreds-agent-memory' ); ?></p>
				<ol>
					<li><?php esc_html_e( 'Go to chatgpt.com/gpts/editor → Configure tab', 'botcreds-agent-memory' ); ?></li>
					<li><?php esc_html_e( 'Add a new Action', 'botcreds-agent-memory' ); ?></li>
					<li><?php esc_html_e( 'Paste the OpenAPI schema below (update the server URL)', 'botcreds-agent-memory' ); ?></li>
					<li><?php esc_html_e( 'Set Authentication to "Basic" and enter username:app_password (no spaces in password)', 'botcreds-agent-memory' ); ?></li>
				</ol>
				<pre class="botcreds-copy-block"><code>{
  "openapi": "3.0.0",
  "info": { "title": "Agent Memory", "version": "1.0.0" },
  "servers": [ { "url": "<?php echo esc_html( $rest_base ); ?>" } ],
  "paths": {
    "/entries": {
      "get": {
        "summary": "List memory entries",
        "operationId": "listEntries",
        "parameters": [
          { "name": "search", "in": "query", "schema": { "type": "string" } },
          { "name": "limit", "in": "query", "schema": { "type": "integer" } }
        ],
        "responses": { "200": { "description": "OK" } }
      },
      "post": {
        "summary": "Create or update a memory entry",
        "operationId": "createEntry",
        "requestBody": {
          "content": { "application/json": { "schema": {
            "type": "object",
            "properties": {
              "key": { "type": "string" },
              "value": { "type": "string" },
              "tags": { "type": "array", "items": { "type": "string" } },
              "author": { "type": "string" }
            },
            "required": ["key", "value"]
          } } }
        },
        "responses": { "200": { "description": "OK" } }
      }
    },
    "/entries/by-key": {
      "get": {
        "summary": "Get entry by key",
        "operationId": "getEntryByKey",
        "parameters": [
          { "name": "key", "in": "query", "required": true, "schema": { "type": "string" } }
        ],
        "responses": { "200": { "description": "OK" } }
      },
      "delete": {
        "summary": "Delete entry by key",
        "operationId": "deleteEntryByKey",
        "parameters": [
          { "name": "key", "in": "query", "required": true, "schema": { "type": "string" } }
        ],
        "responses": { "200": { "description": "OK" } }
      }
    },
    "/status": {
      "get": {
        "summary": "Get plugin status",
        "operationId": "getStatus",
        "responses": { "200": { "description": "OK" } }
      }
    }
  }
}</code></pre>
				<p class="description">
					<?php esc_html_e( 'Note: paste the app password without spaces. GPT Actions base64-encodes the credentials field automatically.', 'botcreds-agent-memory' ); ?>
				</p>
			</div>

			<hr />

			<!-- Codex MCP -->
			<div class="botcreds-setup-section" id="harness-codex" <?php echo $highlight === 'codex' ? 'style="border-left:4px solid #2271b1;padding-left:12px;"' : ''; ?>>
				<h2><?php esc_html_e( 'Codex (MCP endpoint)', 'botcreds-agent-memory' ); ?></h2>
				<p><?php esc_html_e( 'Configure Codex to connect via MCP JSON-RPC:', 'botcreds-agent-memory' ); ?></p>
				<pre class="botcreds-copy-block"><code># Codex MCP config
url = "<?php echo esc_html( $mcp_url ); ?>"
auth = "basic"
username = "Codex"
password = "YOUR_APP_PASSWORD"</code></pre>
				<p class="description">
					<?php esc_html_e( 'Create a WordPress user named "Codex", then generate an app password for it. The MCP endpoint supports all 12 tools including memory_link, memory_links, memory_unlink.', 'botcreds-agent-memory' ); ?>
				</p>
			</div>

			<hr />

			<!-- Shareable links -->
			<div class="botcreds-setup-section">
				<h2><?php esc_html_e( 'Send a Link to an Agent', 'botcreds-agent-memory' ); ?></h2>
				<p><?php esc_html_e( 'These links open this page with a specific harness highlighted:', 'botcreds-agent-memory' ); ?></p>
				<p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=botcreds-memory-setup&harness=openclaw' ) ); ?>" class="button button-small">OpenClaw</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=botcreds-memory-setup&harness=claude-desktop' ) ); ?>" class="button button-small">Claude Desktop</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=botcreds-memory-setup&harness=claude-code' ) ); ?>" class="button button-small">Claude Code</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=botcreds-memory-setup&harness=chatgpt' ) ); ?>" class="button button-small">ChatGPT</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=botcreds-memory-setup&harness=codex' ) ); ?>" class="button button-small">Codex</a>
				</p>
			</div>

			<script>
				// Copy-to-clipboard for code blocks.
				document.querySelectorAll( '.botcreds-copy-block' ).forEach( function( block ) {
					var btn = document.createElement( 'button' );
					btn.textContent = 'Copy';
					btn.className = 'button button-small botcreds-copy-btn';
					btn.style.cssText = 'position:absolute;margin-top:-32px;float:right;';
					btn.onclick = function() {
						var code = block.querySelector( 'code' );
						navigator.clipboard.writeText( code.textContent ).then( function() {
							btn.textContent = 'Copied!';
							setTimeout( function() { btn.textContent = 'Copy'; }, 2000 );
						} );
					};
					block.style.position = 'relative';
					block.appendChild( btn );
				} );
			</script>
		</div>
		<?php
	}
}
