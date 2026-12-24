<?php
/**
 * ML Comum — atualização dos plugins ML pelo GitHub.
 * Version: 1.0.0
 *
 * Uso, no arquivo principal do plugin (depois de incluir ml-comum/carregar.php):
 *   new ML_Comum_Atualizador( __FILE__, array( 'testado' => '7.2' ) );
 *
 * Opções: 'repo' (padrão "<slug>-releases"), 'dono' (padrão "mlopesdesign"), 'testado',
 * 'descricao' (janela "Ver detalhes"). Nome, versão, WordPress e PHP mínimos vêm do cabeçalho do plugin.
 *
 * Como procura a versão nova:
 * 1. API do GitHub. 2. Se ela recusar (comum em hospedagem compartilhada), a página pública
 *    releases/latest. 3. Se as duas falharem, a última versão boa vista nos últimos 7 dias.
 * - Só aceita o ZIP anexado com o nome certo: <slug>-vX.Y.Z.zip (ou o antigo <slug>-X.Y.Z.zip).
 * - Guarda o resultado por 6 horas (15 minutos se falhou). "Verificar novamente" em
 *   Painel > Atualizações consulta na hora.
 *
 * @package ML_Comum
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'ML_Comum_Atualizador', false ) ) {
	return;
}

if ( true ) : // Declaração em bloco: a classe só passa a existir quando a linha acima deixa.

	final class ML_Comum_Atualizador {

		const VERSAO      = '1.0.0';
		const TTL_OK      = 6 * HOUR_IN_SECONDS;
		const TTL_FALHA   = 15 * MINUTE_IN_SECONDS;
		const TTL_ULTIMA  = 7 * DAY_IN_SECONDS;
		const TTL_REPETIR = MINUTE_IN_SECONDS;
		const SEM_REDE    = 'ml_atu_sem_rede'; // Comum a todos os plugins ML: um só espera pelo GitHub fora do ar.

		private string $arquivo;
		private string $base;
		private string $slug;
		private string $dono;
		private string $repo;
		private array $opcoes;
		private ?array $cabecalho = null;
		private bool $conferido   = false;

		public function __construct( string $arquivo_principal, array $opcoes = array() ) {
			$this->arquivo = $arquivo_principal;
			$this->base    = plugin_basename( $arquivo_principal );
			$this->slug    = dirname( $this->base );
			$this->dono    = (string) ( $opcoes['dono'] ?? 'mlopesdesign' );
			$this->repo    = (string) ( $opcoes['repo'] ?? $this->slug . '-releases' );
			$this->opcoes  = $opcoes;

			if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				return;
			}
			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'oferecer' ) );
			add_filter( 'plugins_api', array( $this, 'detalhes' ), 20, 3 );
			add_action( 'upgrader_process_complete', array( $this, 'depois_de_atualizar' ), 10, 2 );
		}

		/** Nomes do que é guardado no banco (para o uninstall.php do plugin apagar). */
		public static function chaves( string $slug ): array {
			$n = 'ml_atu_' . str_replace( '-', '_', $slug );
			return array(
				'transient' => $n,
				'falha'     => $n . '_falha',
				'option'    => $n . '_ultima',
			);
		}

		/** @param mixed $transient @return mixed */
		public function oferecer( $transient ) {
			if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
				return $transient;
			}
			$h         = $this->cabecalho();
			$instalada = (string) ( $transient->checked[ $this->base ] ?? $h['versao'] );
			$nova      = $this->ultima();
			$tem       = $nova && version_compare( $nova['versao'], $instalada, '>' );

			$item = (object) array(
				'id'            => 'github.com/' . $this->dono . '/' . $this->repo,
				'slug'          => $this->slug,
				'plugin'        => $this->base,
				'new_version'   => $tem ? $nova['versao'] : $instalada,
				'url'           => $this->url_repo(),
				'package'       => $tem ? $nova['pacote'] : '',
				'icons'         => $this->icones(),
				'banners'       => array(),
				'banners_rtl'   => array(),
				'tested'        => (string) ( $this->opcoes['testado'] ?? '' ),
				'requires'      => $h['wp'],
				'requires_php'  => $h['php'],
				'compatibility' => new stdClass(),
			);

			$por = $tem ? 'response' : 'no_update'; // no_update mantém o botão de atualização automática.
			$sai = $tem ? 'no_update' : 'response';
			if ( ! isset( $transient->$por ) || ! is_array( $transient->$por ) ) {
				$transient->$por = array();
			}
			$transient->$por[ $this->base ] = $item;
			if ( isset( $transient->$sai ) && is_array( $transient->$sai ) ) {
				unset( $transient->$sai[ $this->base ] );
			}
			return $transient;
		}

		/** Janela "Ver detalhes". @param mixed $result @param mixed $args @return mixed */
		public function detalhes( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? '' ) !== $this->slug ) {
				return $result;
			}
			$h     = $this->cabecalho();
			$nova  = $this->ultima();
			$notas = $nova && '' !== $nova['notas']
				? nl2br( esc_html( $nova['notas'] ) )
				: '<a href="' . esc_url( $this->url_repo() . '/releases' ) . '" target="_blank" rel="noopener">Ver as notas das versões</a>';
			$secoes = array( 'changelog' => $notas );
			if ( ! empty( $this->opcoes['descricao'] ) ) {
				$secoes = array( 'description' => esc_html( (string) $this->opcoes['descricao'] ) ) + $secoes;
			}
			return (object) array(
				'name'          => $h['nome'],
				'slug'          => $this->slug,
				'version'       => $nova ? $nova['versao'] : $h['versao'],
				'author'        => '<a href="https://mlopesdesign.com.br">ML Lopes Design</a>',
				'homepage'      => $h['site'],
				'requires'      => $h['wp'],
				'requires_php'  => $h['php'],
				'tested'        => (string) ( $this->opcoes['testado'] ?? '' ),
				'last_updated'  => $nova ? $nova['data'] : '',
				'download_link' => $nova ? $nova['pacote'] : '',
				'icons'         => $this->icones(),
				'banners'       => array(),
				'sections'      => $secoes,
			);
		}

		/** @param mixed $upgrader @param mixed $extra */
		public function depois_de_atualizar( $upgrader, $extra ): void {
			$meu = is_array( $extra ) && 'plugin' === ( $extra['type'] ?? '' )
				&& ( ( $extra['plugin'] ?? '' ) === $this->base || in_array( $this->base, (array) ( $extra['plugins'] ?? array() ), true ) );
			if ( $meu ) {
				$k = self::chaves( $this->slug );
				delete_site_transient( $k['transient'] );
				delete_site_transient( $k['falha'] );
			}
		}

		// ---------------------------------------------------------------- interno

		/** Última versão publicada: versao, pacote, notas, data. */
		private function ultima(): ?array {
			$k      = self::chaves( $this->slug );
			$forcar = $this->pediu_para_verificar() && ! $this->conferido;
			$guard  = get_site_transient( $k['transient'] );
			if ( is_array( $guard ) && ! empty( $guard['versao'] ) && ( ! $forcar || time() - (int) $guard['em'] < self::TTL_REPETIR ) ) {
				return $guard;
			}
			$falha = (int) get_site_transient( $k['falha'] );
			if ( $falha && ( ! $forcar || time() - $falha < self::TTL_REPETIR ) ) {
				return $this->ultima_boa();
			}
			$sem_rede = (int) get_site_transient( self::SEM_REDE );
			if ( $sem_rede && ( ! $forcar || time() - $sem_rede < self::TTL_REPETIR ) ) {
				return $this->ultima_boa();
			}

			// Marca antes de consultar: pedidos ao mesmo tempo não repetem a consulta.
			set_site_transient( $k['falha'], time(), self::TTL_FALHA );
			$this->conferido = true;
			$nova            = $this->pela_api() ?? $this->pela_pagina();
			if ( null === $nova ) {
				return $this->ultima_boa();
			}
			$nova['em'] = time();
			delete_site_transient( $k['falha'] );
			set_site_transient( $k['transient'], $nova, self::TTL_OK );
			update_site_option( $k['option'], $nova );
			return $nova;
		}

		private function ultima_boa(): ?array {
			$v = get_site_option( self::chaves( $this->slug )['option'] );
			return is_array( $v ) && ! empty( $v['versao'] ) && ! empty( $v['pacote'] ) && time() - (int) ( $v['em'] ?? 0 ) < self::TTL_ULTIMA ? $v : null;
		}

		/** O administrador clicou em "Verificar novamente". */
		private function pediu_para_verificar(): bool {
			return is_admin() && ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ); // phpcs:ignore WordPress.Security.NonceVerification -- só leitura.
		}

		private function pela_api(): ?array {
			$r = wp_remote_get(
				'https://api.github.com/repos/' . $this->dono . '/' . $this->repo . '/releases/latest',
				array(
					'timeout'    => 8,
					'user-agent' => $this->agente(),
					'headers'    => array( 'Accept' => 'application/vnd.github+json' ),
				)
			);
			if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
				return null;
			}
			$d      = json_decode( (string) wp_remote_retrieve_body( $r ), true );
			$tag    = is_array( $d ) ? (string) ( $d['tag_name'] ?? '' ) : '';
			$versao = $this->versao_da_tag( $tag );
			if ( '' === $versao ) {
				return null;
			}
			foreach ( $this->nomes( $versao ) as $nome ) {
				foreach ( (array) ( $d['assets'] ?? array() ) as $a ) {
					if ( is_array( $a ) && ( $a['name'] ?? '' ) === $nome ) {
						return array(
							'versao' => $versao,
							'pacote' => $this->url_zip( $tag, $nome ),
							'notas'  => (string) ( $d['body'] ?? '' ),
							'data'   => (string) ( $d['published_at'] ?? '' ),
						);
					}
				}
			}
			return null;
		}

		/** Sem o limite da API: releases/latest redireciona para a versão; o ZIP só vale se o link existir. */
		private function pela_pagina(): ?array {
			$args = array(
				'timeout'     => 8,
				'redirection' => 0,
				'user-agent'  => $this->agente(),
			);
			$r    = wp_remote_head( $this->url_repo() . '/releases/latest', $args );
			if ( is_wp_error( $r ) ) {
				set_site_transient( self::SEM_REDE, time(), self::TTL_FALHA );
				return null;
			}
			$para = wp_remote_retrieve_header( $r, 'location' );
			$para = is_array( $para ) ? (string) end( $para ) : (string) $para;
			if ( ! preg_match( '#/releases/tag/([^/?\#]+)/?$#', $para, $m ) ) {
				return null;
			}
			$tag    = rawurldecode( $m[1] );
			$versao = $this->versao_da_tag( $tag );
			if ( '' === $versao ) {
				return null;
			}
			foreach ( $this->nomes( $versao ) as $nome ) {
				$url  = $this->url_zip( $tag, $nome );
				$h    = wp_remote_head( $url, $args );
				$code = is_wp_error( $h ) ? 0 : (int) wp_remote_retrieve_response_code( $h );
				if ( $code >= 200 && $code < 400 ) {
					return array(
						'versao' => $versao,
						'pacote' => $url,
						'notas'  => '',
						'data'   => '',
					);
				}
				if ( 404 !== $code ) {
					return null; // Falha de rede não prova que o ZIP falta.
				}
			}
			return null;
		}

		private function versao_da_tag( string $tag ): string {
			return preg_match( '/^v?(\d+(?:\.\d+){1,3})$/i', $tag, $m ) ? $m[1] : '';
		}

		private function nomes( string $versao ): array {
			return array( $this->slug . '-v' . $versao . '.zip', $this->slug . '-' . $versao . '.zip' );
		}

		private function url_repo(): string {
			return 'https://github.com/' . $this->dono . '/' . $this->repo;
		}

		private function url_zip( string $tag, string $nome ): string {
			return $this->url_repo() . '/releases/download/' . rawurlencode( $tag ) . '/' . rawurlencode( $nome );
		}

		private function agente(): string {
			return $this->slug . '/' . $this->cabecalho()['versao'] . '; ' . home_url( '/' );
		}

		private function icones(): array {
			$b = plugin_dir_url( $this->arquivo ) . 'assets/images/';
			return array(
				'1x'      => $b . 'icon-128x128.png',
				'2x'      => $b . 'icon-256x256.png',
				'default' => $b . 'icon-256x256.png',
			);
		}

		private function cabecalho(): array {
			if ( null === $this->cabecalho ) {
				$this->cabecalho = get_file_data(
					$this->arquivo,
					array(
						'nome'   => 'Plugin Name',
						'versao' => 'Version',
						'wp'     => 'Requires at least',
						'php'    => 'Requires PHP',
						'site'   => 'Plugin URI',
					)
				);
			}
			return $this->cabecalho;
		}
	}

endif;
