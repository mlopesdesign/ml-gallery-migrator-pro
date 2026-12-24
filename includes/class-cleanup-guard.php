<?php
/**
 * Trava da limpeza final (NextGEN e Photo Gallery).
 *
 * Nada da origem é apagado sem, nesta ordem:
 *  1. migração daquela origem terminada neste site;
 *  2. cada foto conferida no destino: existe, abre e é igual à original;
 *  3. cópia de segurança compactada da pasta original, gravada e relida;
 *  4. a palavra de confirmação digitada.
 * Tudo é decidido aqui, no servidor. O painel só mostra.
 *
 * @package MLGalleryMigratorPro
 */

namespace MLGMP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CleanupGuard {

	const OPTION       = 'mlgmp_cleanup_guard';
	const OPTION_DONE  = 'mlgmp_finished_sources';
	const WORD         = 'APAGAR';
	const PROOF_TTL    = DAY_IN_SECONDS;
	const TIME_BUDGET  = 8;        // Segundos por pedido.
	const PART_BYTES   = 67108864; // 64 MB por ZIP: cada pedido grava um arquivo inteiro.
	const PART_FILES   = 800;
	const MAX_FAILURES = 100;
	const STEPS        = [ 'options', 'usermeta', 'cron', 'tables', 'dirs' ];

	private static ?CleanupGuard $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function boot(): void {
		add_action( 'wp_ajax_mlgmp_cleanup_scan', [ $this, 'ajax_scan' ] );
		add_action( 'wp_ajax_mlgmp_cleanup_verify', [ $this, 'ajax_verify' ] );
		add_action( 'wp_ajax_mlgmp_cleanup_backup', [ $this, 'ajax_backup' ] );
		add_action( 'wp_ajax_mlgmp_cleanup_batch', [ $this, 'ajax_clean' ] );
		add_action( 'admin_post_mlgmp_cleanup_download', [ $this, 'download' ] );
	}

	// -----------------------------------------------------------------------
	// Migração terminada?
	// -----------------------------------------------------------------------

	/** @return array<string,int> Origem => quando terminou. */
	private static function finished_sources(): array {
		$done = get_option( self::OPTION_DONE, null );
		if ( is_array( $done ) ) {
			return $done;
		}
		// Primeira vez depois da atualização: aproveita a migração já concluída.
		$state = State::get();
		$done  = [];
		if ( State::STATUS_DONE === $state['status'] && ! empty( $state['session_id'] ) ) {
			$done[ self::source( (string) $state['source'] ) ] = time();
		}
		update_option( self::OPTION_DONE, $done, false );
		return $done;
	}

	public static function mark_finished( string $source ): void {
		$done                            = self::finished_sources();
		$done[ self::source( $source ) ] = time();
		update_option( self::OPTION_DONE, $done, false );
	}

	/** Migração começou de novo, foi cancelada ou zerada: a prova anterior não vale mais. */
	public static function forget( string $source ): void {
		$source = self::source( $source );
		$done   = self::finished_sources();
		unset( $done[ $source ] );
		update_option( self::OPTION_DONE, $done, false );
		$rec = self::record( $source );
		unset( $rec['proof'] );
		if ( empty( $rec['clean']['tables'] ) || '' !== self::fingerprint( $source ) ) {
			unset( $rec['clean'] );
		}
		self::save( $source, $rec );
	}

	// -----------------------------------------------------------------------
	// Estado
	// -----------------------------------------------------------------------

	private static function source( string $source ): string {
		return 'photo_gallery' === $source ? 'photo_gallery' : 'ngg';
	}

	private static function label( string $source ): string {
		return 'photo_gallery' === $source ? 'Photo Gallery' : 'NextGEN Gallery';
	}

	private static function record( string $source ): array {
		$all = get_option( self::OPTION, [] );
		return is_array( $all ) && isset( $all[ $source ] ) && is_array( $all[ $source ] ) ? $all[ $source ] : [];
	}

	private static function save( string $source, array $rec ): void {
		$all            = get_option( self::OPTION, [] );
		$all            = is_array( $all ) ? $all : [];
		$all[ $source ] = $rec;
		update_option( self::OPTION, $all, false );
	}

	public static function scan( string $source ): array {
		return 'photo_gallery' === $source ? PhotoGalleryCleaner::scan() : NGGCleaner::scan();
	}

	/** @return string[] Pastas que a limpeza pode apagar. */
	private static function dirs( string $source ): array {
		return 'photo_gallery' === $source ? PhotoGalleryCleaner::find_dirs() : NGGCleaner::find_dirs();
	}

	/** @return string[] Pastas da cópia: as da limpeza e as galerias guardadas em outro lugar. */
	private static function backup_dirs( string $source ): array {
		$dirs = array_map( 'wp_normalize_path', self::dirs( $source ) );
		if ( 'ngg' === $source ) {
			$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
			foreach ( NGGReader::gallery_dirs() as $dir ) {
				$dir    = untrailingslashit( wp_normalize_path( $dir ) );
				$inside = false;
				foreach ( $dirs as $known ) {
					$inside = $inside || 0 === strpos( $dir . '/', $known . '/' );
				}
				if ( ! $inside && 0 === strpos( $dir, $content ) && strlen( $dir ) > strlen( $content ) && is_dir( $dir ) ) {
					$dirs[] = $dir;
				}
			}
		}
		return $dirs;
	}

	/** Muda quando entra ou sai foto na origem. Vazio = origem sem fotos registradas. */
	private static function fingerprint( string $source ): string {
		return 'photo_gallery' === $source ? PhotoGalleryReader::fingerprint() : NGGReader::fingerprint();
	}

	/**
	 * Limpeza já começada com tudo provado: vai até o fim no mesmo dia. Se as tabelas já
	 * saíram por ela, a pasta pode ser limpa depois: não há mais o que conferir e só sai o
	 * que está na cópia de segurança.
	 */
	private static function clean_open( string $source, array $rec ): bool {
		$started = (int) ( $rec['clean']['started'] ?? 0 );
		return $started && ( time() - $started < self::PROOF_TTL || ( ! empty( $rec['clean']['tables'] ) && '' === self::fingerprint( $source ) ) );
	}

	private static function proof_ok( string $source, array $rec ): bool {
		$p = $rec['proof'] ?? [];
		if ( 'ok' !== ( $p['status'] ?? '' ) || (int) $p['total'] <= 0 || (int) $p['ok'] !== (int) $p['total'] ) {
			return false;
		}
		return time() - (int) $p['finished'] < self::PROOF_TTL && self::fingerprint( $source ) === (string) $p['fingerprint'];
	}

	private static function backup_ok( array $rec ): bool {
		$b = $rec['backup'] ?? [];
		if ( 'ok' !== ( $b['status'] ?? '' ) || empty( $b['parts'] ) || ! is_file( $b['dir'] . '/lista.txt' ) ) {
			return false;
		}
		foreach ( $b['parts'] as $part ) {
			$file = $b['dir'] . '/' . $part['name'];
			if ( ! is_file( $file ) || (int) filesize( $file ) !== (int) $part['size'] ) {
				return false;
			}
		}
		return true;
	}

	/** Migração no meio (inclusive entre um lote e outro). */
	private static function migrating(): string {
		$state = State::get();
		return in_array( $state['status'], [ State::STATUS_RUNNING, State::STATUS_PAUSED, State::STATUS_READY ], true )
			? __( 'A migração ainda não terminou. Vá até o fim antes de limpar.', 'ml-gallery-migrator-pro' )
			: '';
	}

	/** Por que a limpeza está travada. Vazio = liberada (falta só a palavra). */
	public static function block_reason( string $source ): string {
		$source = self::source( $source );
		$busy   = self::migrating();
		if ( '' !== $busy ) {
			return $busy;
		}
		$detect = 'photo_gallery' === $source ? PhotoGalleryReader::detect() : NGGReader::detect();
		if ( $detect['plugin_active'] ) {
			/* translators: %s: plugin de origem */
			return sprintf( __( 'O %s ainda está ativo. Desative-o antes de limpar.', 'ml-gallery-migrator-pro' ), self::label( $source ) );
		}
		$rec = self::record( $source );
		if ( ! self::clean_open( $source, $rec ) ) {
			if ( ! isset( self::finished_sources()[ $source ] ) ) {
				/* translators: %s: plugin de origem */
				return sprintf( __( 'A migração do %s não foi concluída neste site.', 'ml-gallery-migrator-pro' ), self::label( $source ) );
			}
			if ( ! self::proof_ok( $source, $rec ) ) {
				$p = $rec['proof'] ?? [];
				if ( 'fail' === ( $p['status'] ?? '' ) ) {
					/* translators: 1: fotos certas, 2: total */
					return sprintf( __( 'Só %1$d de %2$d fotos estão certas no destino. Corrija as que faltam e confira de novo.', 'ml-gallery-migrator-pro' ), (int) $p['ok'], (int) $p['total'] );
				}
				return __( 'Confira as fotos no destino para liberar.', 'ml-gallery-migrator-pro' );
			}
		}
		if ( ! self::backup_ok( $rec ) ) {
			return __( 'Crie a cópia de segurança da pasta original para liberar.', 'ml-gallery-migrator-pro' );
		}
		return '';
	}

	/** Tudo que o painel precisa mostrar. */
	public static function summary( string $source ): array {
		$source  = self::source( $source );
		$rec     = self::record( $source );
		$p       = $rec['proof'] ?? [];
		$b       = $rec['backup'] ?? [];
		$copy_ok = self::backup_ok( $rec );
		$status  = (string) ( $p['status'] ?? '' );
		if ( 'ok' === $status && ! self::proof_ok( $source, $rec ) && ! self::clean_open( $source, $rec ) ) {
			$status = 'expired';
		}
		$parts = [];
		if ( $copy_ok ) {
			foreach ( $b['parts'] as $i => $part ) {
				$parts[] = [
					'name' => $part['name'],
					'size' => size_format( (int) $part['size'], 1 ),
					'url'  => add_query_arg(
						[
							'action'   => 'mlgmp_cleanup_download',
							'source'   => $source,
							'part'     => $i,
							'_wpnonce' => wp_create_nonce( 'mlgmp_cleanup_download' ),
						],
						admin_url( 'admin-post.php' )
					),
				];
			}
		}
		$reason = self::block_reason( $source );
		return [
			'reason' => $reason,
			'free'   => '' === $reason,
			'busy'   => '' !== self::migrating(),
			'proof'  => [
				'status'   => $status,
				'total'    => (int) ( $p['total'] ?? 0 ),
				'checked'  => (int) ( $p['checked'] ?? 0 ),
				'ok'       => (int) ( $p['ok'] ?? 0 ),
				'failures' => array_values( (array) ( $p['failures'] ?? [] ) ),
				'when'     => ! empty( $p['finished'] ) ? wp_date( 'd/m/Y H:i', (int) $p['finished'] ) : '',
			],
			'backup' => [
				'status' => $copy_ok ? 'ok' : ( 'running' === ( $b['status'] ?? '' ) ? 'running' : '' ),
				'files'  => (int) ( $b['files'] ?? 0 ),
				'done'   => (int) ( $b['done'] ?? 0 ),
				'size'   => (string) size_format( (int) ( $b['bytes'] ?? 0 ), 1 ),
				'folder' => ! empty( $b['dir'] ) ? 'wp-content/' . self::relative( (string) $b['dir'] ) : '',
				'parts'  => $parts,
			],
		];
	}

	// -----------------------------------------------------------------------
	// Pedidos do painel
	// -----------------------------------------------------------------------

	private function open_request(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permissão negada.', 'ml-gallery-migrator-pro' ) ], 403 );
		}
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'mlgmp_ajax' ) ) {
			wp_send_json_error( [ 'message' => __( 'A página ficou aberta tempo demais. Recarregue e tente de novo.', 'ml-gallery-migrator-pro' ) ], 403 );
		}
		@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		// A origem vem sempre do pedido: sem ela, nada é feito.
		$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		if ( ! in_array( $source, [ 'ngg', 'photo_gallery' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Origem da limpeza não informada. Recarregue a página.', 'ml-gallery-migrator-pro' ) ], 400 );
		}
		return $source;
	}

	private function fail( string $source, string $message ): void {
		wp_send_json_error(
			[
				'message' => $message,
				'guard'   => self::summary( $source ),
			],
			409
		);
	}

	/** Migração e limpeza dividem a mesma vez: uma não anda enquanto a outra grava. */
	public static function acquire( int $wait ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', 'mlgmp_' . md5( DB_NAME . $wpdb->prefix ), $wait ) );
		foreach ( [ self::OPTION, self::OPTION_DONE, State::OPTION_KEY ] as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		return '0' !== (string) $got;
	}

	private function lock( string $source ): void {
		if ( ! self::acquire( 2 ) ) {
			$this->fail( $source, __( 'Outra etapa da migração ou da limpeza está em andamento. Espere terminar.', 'ml-gallery-migrator-pro' ) );
		}
	}

	public function ajax_scan(): void {
		$source = $this->open_request();
		wp_send_json_success(
			[
				'scan'  => self::scan( $source ),
				'guard' => self::summary( $source ),
			]
		);
	}

	// -----------------------------------------------------------------------
	// 1. Conferência das fotos
	// -----------------------------------------------------------------------

	public function ajax_verify(): void {
		$source = $this->open_request();
		$this->lock( $source );
		foreach ( [ self::migrating(), GalleryPro::message() ] as $problem ) {
			if ( '' !== $problem ) {
				$this->fail( $source, $problem );
			}
		}

		$rec = self::record( $source );
		if ( ! empty( $_POST['restart'] ) || 'running' !== ( $rec['proof']['status'] ?? '' ) ) {
			$print = self::fingerprint( $source );
			if ( '' === $print ) {
				$this->fail( $source, __( 'Não há fotos registradas nesta origem para conferir.', 'ml-gallery-migrator-pro' ) );
			}
			unset( $rec['clean'] );
			$rec['proof'] = [
				'status'      => 'running',
				'fingerprint' => $print,
				'total'       => (int) strtok( $print, ':' ),
				'checked'     => 0,
				'ok'          => 0,
				'cursor'      => 0,
				'failures'    => [],
			];
		}

		$p       = $rec['proof'];
		$started = microtime( true );
		do {
			$rows = 'photo_gallery' === $source
				? PhotoGalleryReader::get_images_batch( (int) $p['cursor'], 50 )
				: NGGReader::get_images_batch( (int) $p['cursor'], 50 );
			$dest = $rows ? $this->destinations( array_map( 'intval', array_column( $rows, 'pid' ) ) ) : [];
			foreach ( $rows as $row ) {
				$pid    = (int) $row['pid'];
				$reason = $this->photo_problem( $source, $row, $dest[ $pid ] ?? [] );
				++$p['checked'];
				$p['cursor'] = $pid;
				if ( '' === $reason ) {
					++$p['ok'];
				} elseif ( count( $p['failures'] ) < self::MAX_FAILURES ) {
					$p['failures'][] = [
						'id'     => $pid,
						'file'   => (string) $row['filename'],
						'folder' => (string) ( $row['gallery_name'] ?? '' ),
						'reason' => $reason,
					];
				}
				if ( microtime( true ) - $started > self::TIME_BUDGET ) {
					break;
				}
			}
		} while ( $rows && microtime( true ) - $started < self::TIME_BUDGET );

		if ( ! $rows ) {
			$whole         = $p['checked'] === $p['total'] && self::fingerprint( $source ) === $p['fingerprint'];
			$p['status']   = $whole && $p['ok'] === $p['total'] ? 'ok' : 'fail';
			$p['finished'] = time();
			$log           = new Logger( (string) State::get()['session_id'], 'limpeza' );
			$text          = sprintf( 'Conferência do %s: %d de %d fotos certas no destino.', self::label( $source ), $p['ok'], $p['total'] );
			if ( 'ok' === $p['status'] ) {
				$log->info( $text );
			} else {
				$log->warning( $text );
			}
		}
		$rec['proof'] = $p;
		self::save( $source, $rec );
		wp_send_json_success(
			[
				'done'  => 'running' !== $p['status'],
				'guard' => self::summary( $source ),
			]
		);
	}

	/**
	 * Registros do destino de cada foto. Só contam fotos ligadas a uma galeria que existe.
	 *
	 * @param int[] $pids
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private function destinations( array $pids ): array {
		global $wpdb;
		static $has_pid = null;
		if ( null === $has_pid ) {
			$has_pid = in_array( 'source_pid', GalleryPro::columns( 'gallery_items' ), true );
		}
		$ti   = GalleryPro::table( 'gallery_items' );
		$tg   = GalleryPro::table( 'galleries' );
		$map  = MigratorInstaller::tables()['id_map'];
		$in   = implode( ',', array_map( 'intval', $pids ) );
		$cols = 'i.file_path, i.file_url, g.slug';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- nomes internos e números.
		$rows = (array) $wpdb->get_results(
			"SELECT m.source_id AS pid, {$cols} FROM {$map} m
			 INNER JOIN {$ti} i ON i.id = m.dest_id INNER JOIN {$tg} g ON g.id = i.gallery_id
			 WHERE m.entity_type = 'image' AND m.status = 'done' AND m.source_id IN ({$in}) ORDER BY m.id DESC",
			ARRAY_A
		);
		if ( $has_pid ) {
			$rows = array_merge(
				$rows,
				(array) $wpdb->get_results(
					"SELECT i.source_pid AS pid, {$cols} FROM {$ti} i INNER JOIN {$tg} g ON g.id = i.gallery_id WHERE i.source_pid IN ({$in})",
					ARRAY_A
				)
			);
		}
		// phpcs:enable
		$out = [];
		foreach ( $rows as $row ) {
			$out[ (int) $row['pid'] ][] = $row;
		}
		return $out;
	}

	/** Vazio = a foto está certa no destino. */
	private function photo_problem( string $source, array $row, array $items ): string {
		$original = 'photo_gallery' === $source ? PhotoGalleryReader::resolve_image_abspath( $row ) : NGGReader::resolve_image_abspath( $row );
		if ( '' === $original || ! is_file( $original ) || ! is_readable( $original ) ) {
			return __( 'o arquivo original não foi encontrado, não dá para comparar', 'ml-gallery-migrator-pro' );
		}
		if ( ! $items ) {
			return __( 'não foi migrada para o ML Gallery Pro', 'ml-gallery-migrator-pro' );
		}
		$size    = (int) filesize( $original );
		$hash    = '';
		$problem = __( 'está no ML Gallery Pro, mas o arquivo não existe na pasta de destino', 'ml-gallery-migrator-pro' );
		foreach ( $items as $item ) {
			$copy = GalleryPro::file_of( $item );
			if ( '' === $copy ) {
				continue;
			}
			if ( $this->inside_source( $source, $copy ) ) {
				$problem = __( 'o ML Gallery Pro usa o arquivo da pasta que seria apagada', 'ml-gallery-migrator-pro' );
				continue;
			}
			if ( $size <= 0 || (int) filesize( $copy ) !== $size ) {
				$problem = __( 'a cópia tem tamanho diferente da original', 'ml-gallery-migrator-pro' );
				continue;
			}
			if ( ! wp_getimagesize( $copy ) ) {
				$problem = __( 'a cópia não abre', 'ml-gallery-migrator-pro' );
				continue;
			}
			if ( '' === $hash ) {
				$hash = (string) hash_file( 'md5', $original );
			}
			if ( '' === $hash || hash_file( 'md5', $copy ) !== $hash ) {
				$problem = __( 'a cópia não é a mesma foto', 'ml-gallery-migrator-pro' );
				continue;
			}
			return '';
		}
		return $problem;
	}

	private function inside_source( string $source, string $file ): bool {
		$file = wp_normalize_path( (string) realpath( $file ) );
		foreach ( self::dirs( $source ) as $dir ) {
			$dir = trailingslashit( wp_normalize_path( (string) realpath( $dir ) ) );
			if ( 0 === strpos( $file, $dir ) ) {
				return true;
			}
		}
		return false;
	}

	// -----------------------------------------------------------------------
	// 2. Cópia de segurança compactada
	// -----------------------------------------------------------------------

	private static function relative( string $path ): string {
		return ltrim( substr( wp_normalize_path( $path ), strlen( wp_normalize_path( WP_CONTENT_DIR ) ) ), '/' );
	}

	public function ajax_backup(): void {
		$source = $this->open_request();
		$this->lock( $source );
		$rec  = self::record( $source );
		$busy = self::migrating();
		if ( '' !== $busy ) {
			$this->fail( $source, $busy );
		}
		if ( ! isset( self::finished_sources()[ $source ] ) || ! self::proof_ok( $source, $rec ) ) {
			$this->fail( $source, __( 'Confira as fotos no destino antes de criar a cópia de segurança.', 'ml-gallery-migrator-pro' ) );
		}
		if ( ! class_exists( '\ZipArchive' ) ) {
			$this->fail( $source, __( 'Este servidor não consegue criar arquivos ZIP. Peça à hospedagem para ligar a extensão "zip" do PHP. A limpeza continua travada.', 'ml-gallery-migrator-pro' ) );
		}

		if ( ! empty( $_POST['restart'] ) || 'running' !== ( $rec['backup']['status'] ?? '' ) ) {
			if ( ! self::backup_ok( $rec ) ) {
				self::drop_partial( (string) ( $rec['backup']['dir'] ?? '' ) );
			}
			$new = $this->start_backup( $source );
			if ( is_string( $new ) ) {
				$this->fail( $source, $new );
			}
			unset( $rec['clean'] );
			$rec['backup'] = $new;
		} else {
			$error = $this->backup_part( $rec['backup'] );
			if ( '' !== $error ) {
				$rec['backup']['status'] = 'fail';
				self::save( $source, $rec );
				$this->fail( $source, $error );
			}
		}
		self::save( $source, $rec );
		wp_send_json_success(
			[
				'done'  => 'ok' === $rec['backup']['status'],
				'guard' => self::summary( $source ),
			]
		);
	}

	/** Tira do servidor uma cópia que não chegou ao fim (só os arquivos que este plugin criou). */
	private static function drop_partial( string $dir ): void {
		$root = wp_normalize_path( WP_CONTENT_DIR ) . '/ml-gallery-backup/';
		$dir  = wp_normalize_path( $dir );
		if ( 0 !== strpos( $dir, $root ) || false !== strpos( $dir, '..' ) || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( array_merge( (array) glob( $dir . '/copia-parte-*' ), [ $dir . '/lista.txt', $dir . '/index.php' ] ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	}

	/** Lista os arquivos e prepara a pasta da cópia. @return array|string */
	private function start_backup( string $source ) {
		$dirs = self::backup_dirs( $source );
		if ( ! $dirs ) {
			return __( 'A pasta original não foi encontrada.', 'ml-gallery-migrator-pro' );
		}
		$root = WP_CONTENT_DIR . '/ml-gallery-backup';
		$dir  = $root . '/' . str_replace( '_', '-', $source ) . '-' . wp_date( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 16, false ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			return __( 'Não consegui criar a pasta da cópia de segurança em wp-content.', 'ml-gallery-migrator-pro' );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions
		foreach ( [ $root, $dir ] as $folder ) {
			if ( ! is_file( $folder . '/index.php' ) ) {
				file_put_contents( $folder . '/index.php', "<?php // Silêncio.\n" );
			}
		}
		file_put_contents( $root . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );

		$list  = fopen( $dir . '/lista.txt', 'wb' );
		$files = 0;
		$bytes = 0;
		if ( ! $list ) {
			return __( 'Não consegui gravar na pasta da cópia de segurança.', 'ml-gallery-migrator-pro' );
		}
		try {
			foreach ( $dirs as $source_dir ) {
				$tree = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $source_dir, \FilesystemIterator::SKIP_DOTS ) );
				foreach ( $tree as $file ) {
					if ( $file->isLink() || ! $file->isFile() ) {
						continue;
					}
					if ( ! $file->isReadable() ) {
						throw new \RuntimeException( self::relative( $file->getPathname() ) );
					}
					$line = rawurlencode( self::relative( $file->getPathname() ) ) . "\t" . $file->getSize() . "\t" . $file->getMTime() . "\n";
					if ( strlen( $line ) !== fwrite( $list, $line ) ) {
						throw new \RuntimeException( 'lista.txt' );
					}
					++$files;
					$bytes += $file->getSize();
				}
			}
		} catch ( \Exception $e ) {
			fclose( $list );
			self::drop_partial( $dir );
			/* translators: %s: arquivo */
			return sprintf( __( 'Não consegui ler: %s. A cópia não foi feita.', 'ml-gallery-migrator-pro' ), $e->getMessage() );
		}
		fclose( $list );
		// phpcs:enable
		if ( ! $files ) {
			self::drop_partial( $dir );
			return __( 'A pasta original está vazia: não há o que copiar.', 'ml-gallery-migrator-pro' );
		}
		$need = (int) ( $bytes * 1.05 ) + 52428800;
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false !== $free && $free < $need ) {
			self::drop_partial( $dir );
			/* translators: 1: espaço necessário, 2: espaço livre */
			return sprintf( __( 'Falta espaço no servidor para a cópia: precisa de %1$s e há %2$s livres. A limpeza continua travada.', 'ml-gallery-migrator-pro' ), size_format( $need, 1 ), size_format( $free, 1 ) );
		}
		return [
			'status' => 'running',
			'dir'    => $dir,
			'files'  => $files,
			'bytes'  => $bytes,
			'done'   => 0,
			'offset' => 0,
			'parts'  => [],
		];
	}

	/** Grava um ZIP inteiro e relê tudo que entrou nele. Vazio = certo. */
	private function backup_part( array &$b ): string {
		$list = fopen( $b['dir'] . '/lista.txt', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $list ) {
			return __( 'A lista da cópia de segurança sumiu. Crie a cópia de novo.', 'ml-gallery-migrator-pro' );
		}
		fseek( $list, (int) $b['offset'] );
		$batch = [];
		$bytes = 0;
		while ( count( $batch ) < self::PART_FILES && $bytes < self::PART_BYTES ) {
			$line = fgets( $list );
			if ( false === $line ) {
				break;
			}
			[ $rel, $size, $time ] = explode( "\t", trim( $line ) );
			$batch[]               = [ rawurldecode( $rel ), (int) $size, (int) $time ];
			$bytes                += (int) $size;
		}
		$offset = ftell( $list );
		fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$changed = __( 'A pasta original mudou durante a cópia. Crie a cópia de novo.', 'ml-gallery-migrator-pro' );
		$bad     = __( 'Não consegui gravar a cópia de segurança. Confira o espaço em disco.', 'ml-gallery-migrator-pro' );
		if ( ! $batch ) {
			return $changed;
		}

		$name = sprintf( 'copia-parte-%03d.zip', count( $b['parts'] ) + 1 );
		$file = $b['dir'] . '/' . $name;
		$zip  = new \ZipArchive();
		if ( true !== $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return $bad;
		}
		foreach ( $batch as [ $rel, $size, $time ] ) {
			$path = WP_CONTENT_DIR . '/' . $rel;
			if ( ! self::unchanged( $path, $size, $time ) ) {
				return $changed;
			}
			if ( ! $zip->addFile( $path, $rel ) ) {
				return $bad;
			}
			// Foto já é compactada: guardar direto é mais rápido e do mesmo tamanho.
			if ( preg_match( '/\.(jpe?g|png|gif|webp|avif|zip|mp4)$/i', $rel ) ) {
				$zip->setCompressionName( $rel, \ZipArchive::CM_STORE );
			}
		}
		if ( ! $zip->close() ) {
			return $bad;
		}

		$check = new \ZipArchive();
		if ( true !== $check->open( $file, \ZipArchive::CHECKCONS ) || $check->numFiles !== count( $batch ) ) {
			return $bad;
		}
		foreach ( $batch as $i => [ $rel, $size, $time ] ) {
			if ( ! $this->entry_ok( $check, $i, $rel, $size ) || ! self::unchanged( WP_CONTENT_DIR . '/' . $rel, $size, $time ) ) {
				$check->close();
				/* translators: %s: arquivo */
				return sprintf( __( 'A cópia de segurança de %s não ficou igual ao original. Crie a cópia de novo.', 'ml-gallery-migrator-pro' ), wp_check_invalid_utf8( $rel ) ?: rawurlencode( $rel ) );
			}
		}
		$check->close();

		$b['parts'][] = [
			'name' => $name,
			'size' => (int) filesize( $file ),
		];
		$b['done']   += count( $batch );
		$b['offset']  = $offset;
		if ( $b['done'] >= $b['files'] ) {
			$b['status']   = 'ok';
			$b['finished'] = time();
		}
		return '';
	}

	/** Lê o arquivo de dentro do ZIP até o fim e compara com o original. */
	private function entry_ok( \ZipArchive $zip, int $index, string $rel, int $size ): bool {
		$original = (string) hash_file( 'md5', WP_CONTENT_DIR . '/' . $rel );
		$in       = method_exists( $zip, 'getStreamIndex' ) ? $zip->getStreamIndex( $index ) : $zip->getStream( $rel );
		if ( ! $in ) {
			$data = $zip->getFromIndex( $index );
			return is_string( $data ) && strlen( $data ) === $size && md5( $data ) === $original;
		}
		$hash = hash_init( 'md5' );
		$read = hash_update_stream( $hash, $in );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $read === $size && hash_final( $hash ) === $original;
	}

	private static function unchanged( string $path, int $size, int $time ): bool {
		clearstatcache( true, $path );
		return is_file( $path ) && (int) filesize( $path ) === $size && (int) filemtime( $path ) === $time;
	}

	/** Baixar uma parte da cópia (a pasta não abre pelo navegador). */
	public function download(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permissão negada.', 'ml-gallery-migrator-pro' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'mlgmp_cleanup_download' );
		$source = self::source( isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '' );
		$b      = self::record( $source )['backup'] ?? [];
		$part   = $b['parts'][ isset( $_GET['part'] ) ? absint( $_GET['part'] ) : 0 ] ?? null;
		$file   = $part ? $b['dir'] . '/' . $part['name'] : '';
		if ( '' === $file || ! is_file( $file ) ) {
			wp_die( esc_html__( 'Cópia de segurança não encontrada.', 'ml-gallery-migrator-pro' ), '', [ 'response' => 404 ] );
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '_', '-', $source ) . '-' . $part['name'] . '"' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	// -----------------------------------------------------------------------
	// 3. Limpeza
	// -----------------------------------------------------------------------

	public function ajax_clean(): void {
		$source = $this->open_request();
		$this->lock( $source );
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		if ( ! in_array( $step, self::STEPS, true ) ) {
			$this->fail( $source, __( 'Etapa de limpeza desconhecida.', 'ml-gallery-migrator-pro' ) );
		}
		$reason = self::block_reason( $source );
		if ( '' !== $reason ) {
			$this->fail( $source, $reason );
		}
		$word = isset( $_POST['confirm'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) : '';
		if ( self::WORD !== $word ) {
			/* translators: %s: palavra */
			$this->fail( $source, sprintf( __( 'Digite %s para confirmar a limpeza.', 'ml-gallery-migrator-pro' ), self::WORD ) );
		}
		// Só apaga foto se a pessoa marcou a opção das pastas.
		if ( 'dirs' === $step && '1' !== ( isset( $_POST['allow_dirs'] ) ? sanitize_key( wp_unslash( $_POST['allow_dirs'] ) ) : '' ) ) {
			$this->fail( $source, __( 'Marque a opção de remover as pastas para apagar as fotos originais.', 'ml-gallery-migrator-pro' ) );
		}

		$rec = self::record( $source );
		if ( ! self::clean_open( $source, $rec ) ) {
			$rec['clean'] = [
				'started' => time(),
				'offset'  => 0,
			];
			self::save( $source, $rec );
			( new Logger( (string) State::get()['session_id'], 'limpeza' ) )->warning(
				sprintf( 'Limpeza do %s confirmada. Cópia de segurança em wp-content/%s.', self::label( $source ), self::relative( $rec['backup']['dir'] ) )
			);
		}

		if ( 'dirs' === $step ) {
			$out = $this->clean_files( $source, $rec );
			self::save( $source, $rec );
		} else {
			$out = 'photo_gallery' === $source ? PhotoGalleryCleaner::clean_step( $step ) : NGGCleaner::clean_step( $step );
			if ( 'tables' === $step ) {
				$rec['clean']['tables'] = time();
				self::save( $source, $rec );
			}
		}
		wp_send_json_success( $out + [ 'step' => $step ] );
	}

	/** Apaga da pasta original só o que está na cópia e não mudou desde então. */
	private function clean_files( string $source, array &$rec ): array {
		$dirs = array_map( 'wp_normalize_path', self::dirs( $source ) );
		$list = fopen( $rec['backup']['dir'] . '/lista.txt', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $list ) {
			$this->fail( $source, __( 'A lista da cópia de segurança sumiu. Nada foi apagado.', 'ml-gallery-migrator-pro' ) );
		}
		$start = microtime( true );
		$files = 0;
		$done  = false;
		fseek( $list, (int) $rec['clean']['offset'] );
		while ( microtime( true ) - $start < self::TIME_BUDGET ) {
			$line = fgets( $list );
			if ( false === $line ) {
				$done = true;
				break;
			}
			[ $rel, $size, $time ] = explode( "\t", trim( $line ) );
			$path                  = wp_normalize_path( WP_CONTENT_DIR . '/' . rawurldecode( $rel ) );
			$owned                 = false;
			foreach ( $dirs as $dir ) {
				$owned = $owned || 0 === strpos( $path, $dir . '/' );
			}
			if ( $owned && false === strpos( $path, '/../' ) && self::unchanged( $path, (int) $size, (int) $time ) ) {
				if ( @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
					++$files;
				} else {
					$rec['clean']['failed'] = (int) ( $rec['clean']['failed'] ?? 0 ) + 1;
				}
			}
			$rec['clean']['offset'] = ftell( $list );
		}
		fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$removed = 0;
		if ( $done ) {
			foreach ( $dirs as $dir ) {
				$removed += self::prune( $dir ) ? 1 : 0;
			}
		}
		$left = count( self::dirs( $source ) );
		$note = '';
		if ( $done && $left ) {
			$failed = (int) ( $rec['clean']['failed'] ?? 0 );
			$note   = $failed
				/* translators: %d: arquivos */
				? sprintf( __( 'O servidor não deixou apagar %d arquivos. Acerte a permissão da pasta e limpe de novo.', 'ml-gallery-migrator-pro' ), $failed )
				: __( 'Sobraram arquivos que entraram ou mudaram depois da cópia de segurança. Eles não foram apagados.', 'ml-gallery-migrator-pro' );
			// Repetir a limpeza recomeça a lista: o que já saiu não existe mais.
			$rec['clean']['offset'] = 0;
			$rec['clean']['failed'] = 0;
		}
		return [
			'label'     => __( 'Pastas', 'ml-gallery-migrator-pro' ),
			'removed'   => $removed,
			'files'     => $files,
			'remaining' => $left,
			'done'      => $done,
			'note'      => $note,
		];
	}

	/** Remove só pastas vazias. */
	private static function prune( string $dir ): bool {
		if ( is_link( $dir ) || ! is_dir( $dir ) ) {
			return false;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' !== $item && '..' !== $item && is_dir( $dir . '/' . $item ) ) {
				self::prune( $dir . '/' . $item );
			}
		}
		return @rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	}
}
