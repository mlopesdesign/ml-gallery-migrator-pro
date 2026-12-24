<?php
/**
 * Contrato com o ML Gallery Pro.
 *
 * Único lugar que conhece os nomes das tabelas e colunas do destino. Antes de gravar, o
 * plugin confere se tudo que ele usa existe: se o ML Gallery Pro mudar a estrutura, a
 * migração avisa e não começa, em vez de quebrar no meio.
 *
 * Colunas tiradas de ml-gallery-pro/includes/Database/Installer.php (0.37.2).
 *
 * @package MLGalleryMigratorPro
 */

namespace MLGMP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class GalleryPro {

	const REQUIRED = [
		'galleries'     => [ 'id', 'title', 'slug', 'description', 'status', 'cover_attachment_id', 'cover_item_id', 'display_type', 'settings_json', 'created_by', 'created_at', 'updated_at' ],
		'albums'        => [ 'id', 'title', 'slug', 'description', 'status', 'cover_attachment_id', 'cover_item_id', 'display_type', 'settings_json', 'created_by', 'created_at', 'updated_at' ],
		'gallery_items' => [ 'id', 'gallery_id', 'file_name', 'file_path', 'file_url', 'thumb_path', 'thumb_url' ],
		'album_items'   => [ 'id', 'album_id', 'item_type', 'item_id', 'sort_order', 'created_at', 'updated_at' ],
	];

	/** Nome completo de uma tabela do destino. */
	public static function table( string $key ): string {
		global $wpdb;
		return $wpdb->prefix . 'mlgp_' . $key;
	}

	/** Pasta das fotos do destino. */
	public static function media_dir(): string {
		return WP_CONTENT_DIR . '/ml-gallery';
	}

	/** @return string[] Colunas de uma tabela do destino (vazio se ela não existe). */
	public static function columns( string $key ): array {
		global $wpdb;
		$table = self::table( $key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'strval', (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ) );
	}

	/** Onde está o arquivo de um item do ML Gallery Pro ('' se não existe). */
	public static function file_of( array $item ): string {
		$root  = self::media_dir() . '/';
		$path  = (string) $item['file_path'];
		$tries = [];
		if ( '' !== $path ) {
			$tries[] = path_is_absolute( $path ) ? $path : $root . $item['slug'] . '/' . $path;
			$tries[] = $root . ltrim( $path, '/\\' );
		}
		$url  = (string) $item['file_url'];
		$from = strpos( $url, '/ml-gallery/' );
		if ( false !== $from ) {
			$tries[] = $root . rawurldecode( (string) strtok( substr( $url, $from + 12 ), '?' ) );
		}
		foreach ( $tries as $try ) {
			if ( is_file( $try ) && is_readable( $try ) ) {
				return $try;
			}
		}
		return '';
	}

	/** O que falta no destino. Vazio = pode gravar. */
	public static function message(): string {
		$missing = [];
		foreach ( self::REQUIRED as $key => $needed ) {
			$has = self::columns( $key );
			if ( ! $has ) {
				$missing[] = self::table( $key );
				continue;
			}
			foreach ( array_diff( $needed, $has ) as $column ) {
				$missing[] = self::table( $key ) . '.' . $column;
			}
		}
		if ( ! $missing ) {
			return '';
		}
		return sprintf(
			/* translators: %s: lista de tabelas e colunas */
			__( 'O ML Gallery Pro deste site não tem a estrutura esperada. Atualize o ML Gallery Pro e este plugin. Falta: %s.', 'ml-gallery-migrator-pro' ),
			implode( ', ', $missing )
		);
	}
}
