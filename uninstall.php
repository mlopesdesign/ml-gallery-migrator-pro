<?php
/**
 * Uninstall file for ML Gallery Migrator Pro.
 * 
 * This file is run when the plugin is deleted from the WordPress admin.
 * It removes all plugin-specific data: tables, options, and logs.
 * 
 * @package MLGalleryMigratorPro
 */

// If uninstall not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/**
 * 1. Remove database tables
 */
$tables = [
	// Nomes reais criados por includes/class-installer.php (antes a lista tinha nomes inexistentes).
	$wpdb->prefix . 'mlgmp_migration_log',
	$wpdb->prefix . 'mlgmp_id_map',
];

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS $table" );
}

/**
 * 2. Remove options from wp_options
 */
$options = [
	'mlgmp_state',
	'mlgmp_pending_gallery_covers',
	'mlgmp_pending_album_covers',
	'mlgmp_version',
	'mlgmp_cleanup_guard',
	'mlgmp_finished_sources',
	'mlgmp_session_sources',
];

foreach ( $options as $option ) {
	delete_option( $option );
}
delete_site_transient( 'mlgmp_github_release_v2' );
delete_site_transient( 'mlgmp_github_release_latest' );
delete_site_transient( 'ml_atu_ml_gallery_migrator_pro' );
delete_site_transient( 'ml_atu_ml_gallery_migrator_pro_falha' );
delete_site_option( 'ml_atu_ml_gallery_migrator_pro_ultima' );

/**
 * 3. Note: We DO NOT remove physical files in /wp-content/ml-gallery/
 * because they are considered migrated assets belonging to the user's library.
 * The plugin is a migrator; the assets stay.
 * A cópia de segurança em /wp-content/ml-gallery-backup/ também fica: é da pessoa.
 */

/**
 * 4. 1.1.0: licença pelo site tools — a licença local fica (reinstalar recupera);
 * só a renovação diária é desagendada.
 */
wp_clear_scheduled_hook( 'mllc_ml_gallery_migrator_pro_refresh' );
