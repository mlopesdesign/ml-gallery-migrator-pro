<?php
/**
 * ML Comum — carregador das peças comuns dos plugins ML (licença e atualizador).
 *
 * Copie a pasta ml-comum inteira para includes/ do plugin, sem alterar nada, e inclua só este
 * arquivo. Quando vários plugins do site têm a pasta, é usada sempre a peça de MAIOR versão,
 * não importa qual plugin carregou primeiro.
 *
 * Este arquivo deve mudar o mínimo possível: dele vale a primeira cópia carregada. Correções
 * vão em licenca.php e atualizador.php, subindo o número "Version" do cabeçalho.
 *
 * @package ML_Comum
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'ml_comum_pastas' ) ) {

	/** Pastas ml-comum conhecidas neste site: as já registradas e as dos plugins ativos. */
	function ml_comum_pastas( string $nova = '' ): array {
		static $registradas = array();
		if ( '' !== $nova ) {
			$registradas[ wp_normalize_path( $nova ) ] = true;
			return array();
		}
		$pastas = $registradas;
		$ativos = wp_get_active_and_valid_plugins();
		if ( is_multisite() ) {
			$ativos = array_merge( $ativos, wp_get_active_network_plugins() );
		}
		foreach ( $ativos as $arquivo ) {
			$pastas[ wp_normalize_path( dirname( $arquivo ) . '/includes/ml-comum' ) ] = true;
		}
		return array_keys( $pastas );
	}

	/** Caminho da cópia de maior versão de uma peça ('' se não houver). */
	function ml_comum_escolher( string $peca ): string {
		$melhor = '';
		$maior  = '';
		foreach ( ml_comum_pastas() as $pasta ) {
			$arquivo = $pasta . '/' . $peca;
			if ( ! is_file( $arquivo ) || ! is_readable( $arquivo ) ) {
				continue;
			}
			$versao = (string) get_file_data( $arquivo, array( 'v' => 'Version' ) )['v'];
			if ( '' !== $versao && ( '' === $maior || version_compare( $versao, $maior, '>' ) ) ) {
				$maior  = $versao;
				$melhor = $arquivo;
			}
		}
		return $melhor;
	}

	/**
	 * Carrega a peça na primeira vez que alguém usa a classe. Os nomes antigos do cliente de
	 * licença apontam para a peça nova: plugin antigo que carrega depois já usa a correção.
	 */
	function ml_comum_autoload( string $classe ): void {
		$pecas = array(
			'ML_Comum_Licenca'     => 'licenca.php',
			'ML_Comum_Atualizador' => 'atualizador.php',
		);
		if ( isset( $pecas[ $classe ] ) ) {
			$arquivo = ml_comum_escolher( $pecas[ $classe ] );
			if ( '' !== $arquivo ) {
				require_once $arquivo;
			}
			return;
		}
		if ( in_array( $classe, array( 'ML_License_Client_V2', 'ML_License_Client_V3' ), true ) && class_exists( 'ML_Comum_Licenca' ) ) {
			class_alias( 'ML_Comum_Licenca', $classe );
		}
	}

	spl_autoload_register( 'ml_comum_autoload' );

	// Protege também os plugins antigos que carregaram antes e já têm o cliente velho em memória.
	add_action(
		'plugins_loaded',
		static function (): void {
			if ( class_exists( 'ML_Comum_Licenca' ) ) {
				ML_Comum_Licenca::proteger_antigos();
			}
		},
		0
	);
}

ml_comum_pastas( __DIR__ );
