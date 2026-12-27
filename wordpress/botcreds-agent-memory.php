<?php
/**
 * Plugin Name: BotCreds Agent Memory
 * Plugin URI:  https://botcreds.com/
 * Description: Portable memory store for AI agents. REST API + MCP endpoint with entry relationships. KV mode by default, semantic vector search when OpenAI key is configured.
 * Version:     3.4.0
 * Author:      Joe Boydston
 * Author URI:  https://botcreds.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: botcreds-agent-memory
 * Requires at least: 5.6
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BOTCREDS_MEMORY_VERSION', '3.4.0' );
define( 'BOTCREDS_MEMORY_FILE', __FILE__ );
define( 'BOTCREDS_MEMORY_DIR', plugin_dir_path( __FILE__ ) );

/*
 * Include class files.
 */
require_once BOTCREDS_MEMORY_DIR . 'includes/class-db.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-access-control.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-agent-scope.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-agent-scope-admin.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-embeddings.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-backfill.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-sync.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-archive.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-checkpoints.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-sessions.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-artifacts.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-proposals.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-native-processor.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-applications.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-suggestions.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-rest-api.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-mcp.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-settings.php';
require_once BOTCREDS_MEMORY_DIR . 'includes/class-hardening.php';

/*
 * Activation: create the custom table and backfill namespaces.
 */
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_DB', 'create_table' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Backfill', 'install' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Sync', 'install' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Archive', 'install' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Checkpoints', 'install' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Sessions', 'install' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Artifacts', 'install' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Proposals', 'install' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_DB', 'backfill_namespaces' ) );
register_activation_hook( BOTCREDS_MEMORY_FILE, array( 'Botcreds_Memory_Hardening', 'on_activation' ) );

/*
 * Deactivation: clean up all scheduled cron events.
 */
register_deactivation_hook( BOTCREDS_MEMORY_FILE, 'botcreds_memory_deactivation' );

/**
 * Clean up cron events on deactivation.
 */
function botcreds_memory_deactivation() {
	// Unschedule the backfill event.
	$timestamp = wp_next_scheduled( 'botcreds_memory_backfill_embeddings' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'botcreds_memory_backfill_embeddings' );
	}

	// Unschedule any pending embed events. Since they carry an entry ID arg,
	// clear all matching events by removing the hook entirely.
	wp_unschedule_hook( 'botcreds_memory_embed_entry' );
}

/*
 * Upgrade existing installs: run schema migrations when DB version is behind.
 */
add_action( 'plugins_loaded', 'botcreds_memory_maybe_upgrade' );

/**
 * Run schema upgrades when the stored DB version is behind the current version.
 */
function botcreds_memory_maybe_upgrade() {
	if ( version_compare( get_option( 'botcreds_memory_db_version', '0' ), BOTCREDS_MEMORY_VERSION, '<' ) ) {
		Botcreds_Memory_DB::create_table();
		Botcreds_Memory_DB::backfill_namespaces();
	}
	if ( get_option( 'botcreds_memory_proposal_schema', '' ) !== '1' ) {
		Botcreds_Memory_Proposals::install();
	}
	if ( get_option( 'botcreds_memory_sync_schema', '' ) !== '2' ) {
		Botcreds_Memory_Sync::install();
	}
	if ( get_option( 'botcreds_memory_artifact_schema', '' ) !== '1' ) {
		Botcreds_Memory_Artifacts::install();
	}
	if ( get_option( 'botcreds_memory_session_schema', '' ) !== '1' ) {
		Botcreds_Memory_Sessions::install();
	}
	if ( get_option( 'botcreds_memory_checkpoint_schema', '' ) !== '1' ) {
		Botcreds_Memory_Checkpoints::install();
	}
	if ( get_option( 'botcreds_memory_archive_schema', '' ) !== '2' ) {
		Botcreds_Memory_Archive::install();
	}
	if ( get_option( 'botcreds_memory_backfill_schema', '' ) !== '1' ) {
		Botcreds_Memory_Backfill::install();
	}
}

/*
 * Register WP-Cron action hooks.
 */
add_action( 'botcreds_memory_embed_entry', array( 'Botcreds_Memory_Embeddings', 'cron_embed_entry' ) );
add_action( 'botcreds_memory_backfill_embeddings', array( 'Botcreds_Memory_Embeddings', 'cron_backfill' ) );

/*
 * Register REST API routes.
 */
Botcreds_Memory_Hardening::init();
Botcreds_Memory_Agent_Scope_Admin::init();
add_action( 'rest_api_init', array( 'Botcreds_Memory_REST_API', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Agent_Scope', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_MCP', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Backfill', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Sync', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Archive', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Checkpoints', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Sessions', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Artifacts', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Proposals', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Native_Processor', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Applications', 'register_routes' ) );
// Register after the parent menu so WordPress assigns the correct page hook and URL.
add_action( 'admin_menu', array( 'Botcreds_Memory_Suggestions', 'menu' ), 20 );

/*
 * Admin menu and settings.
 */
add_action( 'admin_menu', array( 'Botcreds_Memory_Settings', 'add_menus' ) );
add_action( 'admin_init', array( 'Botcreds_Memory_Settings', 'register_settings' ) );
add_action( 'rest_api_init', array( 'Botcreds_Memory_Settings', 'register_settings' ) );
add_action( 'admin_enqueue_scripts', 'botcreds_memory_admin_assets' );

/**
 * Enqueue admin CSS on plugin pages only.
 *
 * @param string $hook_suffix The current admin page hook suffix.
 */
function botcreds_memory_admin_assets( $hook_suffix ) {
	// Only load on our own admin pages.
	if ( strpos( $hook_suffix, 'botcreds-memory' ) === false ) {
		return;
	}
	wp_enqueue_style(
		'botcreds-memory-admin',
		plugins_url( 'assets/admin.css', BOTCREDS_MEMORY_FILE ),
		array(),
		BOTCREDS_MEMORY_VERSION
	);
}

/*
 * Access control hooks for user profile pages.
 */
add_action( 'show_user_profile', array( 'Botcreds_Memory_Access_Control', 'render_user_fields' ) );
add_action( 'edit_user_profile', array( 'Botcreds_Memory_Access_Control', 'render_user_fields' ) );
add_action( 'personal_options_update', array( 'Botcreds_Memory_Access_Control', 'save_user_fields' ) );
add_action( 'edit_user_profile_update', array( 'Botcreds_Memory_Access_Control', 'save_user_fields' ) );

// Manual worker does not depend on WP-Cron spawning. CLI authorization is host access.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'agent-memory backfill', function ( $args ) {
		$action = $args[0] ?? 'status';
		if ( ! in_array( $action, array( 'status', 'start', 'run', 'retry' ), true ) ) {
			WP_CLI::error( 'Use status, start, run or retry.' );
		}
		$result = $action === 'status' ? Botcreds_Memory_Backfill::status()
			: ( $action === 'run' ? Botcreds_Memory_Backfill::run() : Botcreds_Memory_Backfill::start( $action === 'retry' ) );
		WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		if ( ! empty( $result['error'] ) || ! empty( $result['busy'] ) || ! empty( $result['paused'] ) ) {
			WP_CLI::halt( 1 );
		}
	} );
}

// Exact archive enrollment is opt-in and independent of legacy KV prefix grants.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'agent-memory archive-scope', function ( $args ) {
		if ( count( $args ) < 2 || ! Botcreds_Memory_Archive::valid_scope( $args[0] ) ) {
			WP_CLI::error( 'Use: wp agent-memory archive-scope project/name USER_ID [USER_ID ...], or project/name revoke.' );
		}
		$scope = array_shift( $args );
		$grants = get_option( Botcreds_Memory_Archive::SCOPES, array() );
		if ( $args === array( 'revoke' ) ) {
			unset( $grants[ $scope ] );
		} else {
			$users = array();
			foreach ( $args as $id ) {
				if ( ! ctype_digit( (string) $id ) || (int) $id < 1 || ! get_user_by( 'id', (int) $id ) ) {
					WP_CLI::error( 'Every grant must name an existing numeric WordPress user ID.' );
				}
				$users[] = (int) $id;
			}
			$grants[ $scope ] = array_values( array_unique( $users ) );
		}
		update_option( Botcreds_Memory_Archive::SCOPES, $grants, false );
		WP_CLI::success( 'Archive enrollment updated. Clients still require explicit local enrollment.' );
	} );
}
