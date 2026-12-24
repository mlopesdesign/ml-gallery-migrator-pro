<?php
/**
 * Limpeza do Photo Gallery: o que existe e as etapas do banco. Quem autoriza é CleanupGuard.
 *
 * @package MLGalleryMigratorPro
 */

namespace MLGMP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PhotoGalleryCleaner {

	const OPTION_LIKE   = [ 'wd_bwg%', 'bwg_%', 'photo_gallery%', 'widget_bwg%', '_transient_bwg_%', '_site_transient_bwg_%' ];
	const USERMETA_LIKE = [ 'bwg_%', 'wd_bwg%' ];

	private static ?PhotoGalleryCleaner $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function boot(): void {
		add_action( 'admin_post_mlgmp_photo_gallery_cleanup', [ $this, 'handle_cleanup_request' ] );
	}

	public static function scan(): array {
		global $wpdb;
		$tables = self::find_tables();
		$dirs   = self::find_dirs();
		$option_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options}
				 WHERE option_name LIKE %s
				    OR option_name LIKE %s
				    OR option_name LIKE %s
				    OR option_name LIKE %s
				    OR option_name LIKE %s
				    OR option_name LIKE %s",
				'wd_bwg%',
				'bwg_%',
				'photo_gallery%',
				'widget_bwg%',
				'_transient_bwg_%',
				'_site_transient_bwg_%'
			)
		);
		$usermeta_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta}
				 WHERE meta_key LIKE %s OR meta_key LIKE %s",
				'bwg_%',
				'wd_bwg%'
			)
		);
		$cron_hooks = self::find_cron_hooks();
		$detection  = PhotoGalleryReader::detect();

		return [
			'tables'        => $tables,
			'tables_count'  => count( $tables ),
			'options_count' => $option_count,
			'usermeta_count'=> $usermeta_count,
			'cron_hooks'    => $cron_hooks,
			'cron_count'    => count( $cron_hooks ),
			'dirs'          => $dirs,
			'dirs_count'    => count( $dirs ),
			'plugin_active' => (bool) $detection['plugin_active'],
			'detected'      => ! empty( $tables ) || $option_count > 0 || $usermeta_count > 0 || ! empty( $dirs ) || ! empty( $cron_hooks ) || ! empty( $detection['tables_found'] ),
		];
	}

	/**
	 * Caminho antigo (formulário sem JavaScript). Não apaga mais nada: a limpeza só anda pelo
	 * painel, depois da conferência das fotos, da cópia de segurança e da palavra digitada.
	 */
	public function handle_cleanup_request(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permissão negada.', 'ml-gallery-migrator-pro' ) );
		}
		check_admin_referer( 'mlgmp_photo_gallery_cleanup', 'mlgmp_cleanup_nonce' );
		wp_safe_redirect(
			add_query_arg(
				[
					'page'               => MLGMP_SLUG,
					'mlgmp_cleanup'      => 'locked',
					'mlgmp_cleanup_kind' => 'photo_gallery',
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Uma etapa da limpeza do banco. Só a trava (CleanupGuard) chama, depois de conferir tudo.
	 *
	 * @return array<string,mixed>
	 */
	public static function clean_step( string $step ): array {
		global $wpdb;
		$limit   = 200;
		$removed = 0;
		$done    = true;
		$labels  = [
			'options'  => __( 'Opções e temporários', 'ml-gallery-migrator-pro' ),
			'usermeta' => __( 'Dados de usuário', 'ml-gallery-migrator-pro' ),
			'cron'     => __( 'Tarefas agendadas', 'ml-gallery-migrator-pro' ),
			'tables'   => __( 'Tabelas', 'ml-gallery-migrator-pro' ),
		];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		switch ( $step ) {
			case 'options':
				$like  = implode( ' OR ', array_fill( 0, count( self::OPTION_LIKE ), 'option_name LIKE %s' ) );
				$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE {$like} LIMIT %d", [ ...self::OPTION_LIKE, $limit ] ) );
				foreach ( $names as $name ) {
					$removed += delete_option( $name ) ? 1 : 0;
				}
				$done = count( $names ) < $limit || 0 === $removed;
				break;

			case 'usermeta':
				if ( is_multisite() ) {
					break; // Usuários são da rede inteira: outro site pode usar.
				}
				$like = implode( ' OR ', array_fill( 0, count( self::USERMETA_LIKE ), 'meta_key LIKE %s' ) );
				$ids  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT umeta_id FROM {$wpdb->usermeta} WHERE {$like} LIMIT %d", [ ...self::USERMETA_LIKE, $limit ] ) );
				foreach ( $ids as $id ) {
					$removed += $wpdb->delete( $wpdb->usermeta, [ 'umeta_id' => (int) $id ], [ '%d' ] ) ? 1 : 0;
				}
				$done = count( $ids ) < $limit || 0 === $removed;
				break;

			case 'cron':
				foreach ( self::find_cron_hooks() as $hook ) {
					$removed += (int) wp_unschedule_hook( $hook );
				}
				break;

			case 'tables':
				foreach ( self::find_tables() as $table ) {
					$removed += false !== $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ) ? 1 : 0;
				}
				break;
		}
		// phpcs:enable
		return [
			'label'   => $labels[ $step ] ?? $step,
			'removed' => $removed,
			'done'    => $done,
		];
	}

	private static function find_tables(): array {
		global $wpdb;
		$tables = [];
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'bwg_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $rows ) {
			$tables = array_merge( $tables, $rows );
		}
		$tables = array_values( array_unique( array_filter( array_map( 'strval', $tables ) ) ) );
		sort( $tables );
		return $tables;
	}

	public static function find_dirs(): array {
		$dirs = [];
		// A pasta de uploads deste site: em rede (multisite) cada site tem a sua.
		$base    = wp_normalize_path( wp_get_upload_dir()['basedir'] );
		$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		if ( 0 !== strpos( $base . '/', $content ) ) {
			return $dirs;
		}
		$candidates = [
			$base . '/photo-gallery',
			$base . '/bwg_uploads',
			$base . '/bwg',
		];
		foreach ( $candidates as $dir ) {
			if ( file_exists( $dir ) ) {
				$dirs[] = $dir;
			}
		}
		return $dirs;
	}

	private static function find_cron_hooks(): array {
		$cron = _get_cron_array();
		$hooks = [];
		if ( ! is_array( $cron ) ) {
			return $hooks;
		}
		foreach ( $cron as $events ) {
			if ( ! is_array( $events ) ) {
				continue;
			}
			foreach ( $events as $hook => $instances ) {
				$hook_l = strtolower( (string) $hook );
				if ( false !== strpos( $hook_l, 'bwg' ) || false !== strpos( $hook_l, 'photo_gallery' ) || false !== strpos( $hook_l, 'photo-gallery' ) ) {
					$hooks[] = (string) $hook;
				}
			}
		}
		$hooks = array_values( array_unique( $hooks ) );
		sort( $hooks );
		return $hooks;
	}
}
