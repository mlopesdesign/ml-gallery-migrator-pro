<?php
/**
 * ML Comum — licença dos plugins ML (site tools.mlopesdesign.com.br, módulo ML License Hub).
 * Version: 4.0.0
 *
 * Reúne as versões anteriores (ML_License_Client_V2 e V3): mesmos métodos, mesmos dados salvos.
 * Quem já tinha licença ou teste não precisa fazer nada.
 *
 * Uso:
 *   $licenca = new ML_Comum_Licenca( array(
 *       'api_base'   => 'https://tools.mlopesdesign.com.br/wp-json/mllh/v1',
 *       'product'    => 'slug-do-plugin',
 *       'public_key' => '...chave pública do Hub...',
 *       'version'    => PREFIXO_VERSION,
 *   ) );
 *   start_trial(), activate( $chave ), refresh(), deactivate(), is_premium(), is_stale(), state()
 *
 * Regras:
 * - A resposta do servidor vem assinada (Ed25519) e é conferida com a chave pública.
 * - Confere sozinho uma vez por dia.
 * - Só perde o acesso quando o servidor NEGA (revogada, cancelada, vencida, site não ativado)
 *   ou quando passa a data de vencimento. Servidor fora do ar, em manutenção, erro 5xx, limite
 *   de consultas ou bloqueio no caminho não derrubam a licença de ninguém.
 *
 * @package ML_Comum
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'ML_Comum_Licenca', false ) ) {
	return;
}

if ( true ) : // Declaração em bloco: a classe só passa a existir quando a linha acima deixa.

	final class ML_Comum_Licenca {

		const VERSAO = '4.0.0';

		private string $api_base;
		private string $product;
		private string $public_key;
		private string $version;
		private string $option;

		public function __construct( array $config ) {
			$this->api_base   = untrailingslashit( (string) $config['api_base'] );
			$this->product    = sanitize_key( (string) $config['product'] );
			$this->public_key = (string) $config['public_key'];
			$this->version    = (string) ( $config['version'] ?? '' );
			$this->option     = 'mllc_' . str_replace( '-', '_', $this->product );

			$hook = $this->option . '_refresh';
			add_action( $hook, array( $this, 'refresh' ) );
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
			}
		}

		/** Nome do evento diário (para o plugin desagendar ao desinstalar). */
		public function cron_hook(): string {
			return $this->option . '_refresh';
		}

		/** Nome da option local. */
		public function option_name(): string {
			return $this->option;
		}

		/** ID deste site: sha256 do home_url normalizado. */
		public function instance_id(): string {
			$home = strtolower( untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) ) );
			return hash( 'sha256', $this->product . '|' . $home );
		}

		/** Ativa uma chave comprada. @return array|WP_Error */
		public function activate( string $key ) {
			$key = strtoupper( trim( $key ) );
			if ( '' === $key ) {
				return new WP_Error( 'empty_key', 'Informe a chave da licença.' );
			}
			$resp = $this->post(
				'license/activate',
				array(
					'license_key'    => $key,
					'instance_label' => $this->label(),
					'kind'           => 'domain',
				)
			);
			if ( is_wp_error( $resp ) ) {
				return $resp;
			}
			return $this->store( $key, $resp, 'license' );
		}

		/**
		 * Inicia (ou retoma) o teste grátis deste site. O servidor guarda o início do teste por
		 * site: reinstalar o plugin não reinicia a contagem.
		 *
		 * @return array|WP_Error
		 */
		public function start_trial() {
			$resp = $this->post( 'license/trial', array( 'instance_label' => $this->label() ) );
			if ( is_wp_error( $resp ) ) {
				if ( self::is_denial( (string) $resp->get_error_code() ) ) {
					$this->save_error( '', 'trial', (string) $resp->get_error_code(), $resp->get_error_message() );
				}
				return $resp;
			}
			return $this->store( '', $resp, 'trial' );
		}

		/** Confere de novo no servidor (uma vez por dia e no botão "Conferir agora"). @return array|WP_Error */
		public function refresh() {
			$saved = $this->saved();
			$key   = (string) ( $saved['license_key'] ?? '' );

			if ( '' !== $key ) {
				$resp = $this->post( 'license/validate', array( 'license_key' => $key ) );
				if ( ! is_wp_error( $resp ) ) {
					return $this->store( $key, $resp, 'license' );
				}
				if ( self::is_denial( (string) $resp->get_error_code() ) ) {
					$this->save_error( $key, 'license', (string) $resp->get_error_code(), $resp->get_error_message() );
				} else {
					$this->note_refresh_error( $resp );
				}
				return $resp;
			}

			if ( 'trial' === (string) ( $saved['mode'] ?? '' ) ) {
				$trial = $this->start_trial();
				if ( is_wp_error( $trial ) && ! self::is_denial( (string) $trial->get_error_code() ) ) {
					$this->note_refresh_error( $trial );
				}
				return $trial;
			}

			return $this->state();
		}

		/** Libera este site no servidor e apaga o estado local. @return true */
		public function deactivate() {
			$saved = $this->saved();
			if ( ! empty( $saved['license_key'] ) ) {
				$this->post( 'license/deactivate', array( 'license_key' => $saved['license_key'] ) );
			}
			// Um teste em andamento continua valendo: volta para ele em vez de travar o site.
			if ( ! empty( $saved['trial_used'] ) ) {
				update_option( $this->option, array( 'mode' => 'trial', 'trial_used' => 1 ), false );
				$this->start_trial();
				return true;
			}
			delete_option( $this->option );
			return true;
		}

		/** Teste ou licença válidos agora. */
		public function is_premium(): bool {
			return ! empty( $this->state()['active'] );
		}

		/** Vale a pena conferir de novo: prova vencida ou conferida há mais de 12 horas. */
		public function is_stale(): bool {
			$saved = $this->saved();
			if ( empty( $saved['license_key'] ) && 'trial' !== (string) ( $saved['mode'] ?? '' ) ) {
				return false;
			}
			$payload = ! empty( $saved['token'] ) ? $this->verify( (string) $saved['token'] ) : null;
			return ! $payload || (int) ( $payload['exp'] ?? 0 ) <= time() || time() - (int) ( $saved['checked_at'] ?? 0 ) > 12 * HOUR_IN_SECONDS;
		}

		/**
		 * Estado local (sem rede), conferindo a assinatura.
		 *
		 * Chaves: active, mode (trial|license|none), plan, status, expires_at, days_left, key_masked,
		 * trial_used, message, expired_at, refresh_error (null ou code/message/time), checked_at, proof_until.
		 */
		public function state(): array {
			$saved   = $this->saved();
			$key     = (string) ( $saved['license_key'] ?? '' );
			$mode    = (string) ( $saved['mode'] ?? ( '' === $key ? '' : 'license' ) );
			$payload = ! empty( $saved['token'] ) ? $this->verify( (string) $saved['token'] ) : null;

			$state = array(
				'active'        => false,
				'mode'          => '' === $mode ? 'none' : $mode,
				'plan'          => '',
				'status'        => (string) ( $saved['error'] ?? ( '' === $mode ? 'none' : 'needs_check' ) ),
				'expires_at'    => null,
				'days_left'     => null,
				'key_masked'    => '' !== $key ? substr( $key, 0, 3 ) . '•••••-' . substr( $key, -5 ) : '',
				'trial_used'    => ! empty( $saved['trial_used'] ) || 'trial' === $mode,
				'message'       => (string) ( $saved['message'] ?? '' ),
				'expired_at'    => 0,
				'refresh_error' => isset( $saved['refresh_error'] ) && is_array( $saved['refresh_error'] ) ? $saved['refresh_error'] : null,
				'checked_at'    => (int) ( $saved['checked_at'] ?? 0 ),
				'proof_until'   => (int) ( $payload['exp'] ?? 0 ),
			);
			if ( ! $payload ) {
				return $state;
			}

			$expires_at = isset( $payload['expires_at'] ) ? (string) $payload['expires_at'] : '';
			$end        = '' !== $expires_at ? strtotime( $expires_at ) : false;
			$proof      = (int) ( $payload['exp'] ?? 0 );
			// A prova assinada já respeita o vencimento e a tolerância definida no servidor.
			// Sem conferência recente, vale até o vencimento da licença; sem data (vitalícia), até o
			// servidor negar. O teste grátis precisa sempre de prova em dia ou de data de término.
			$within = '' !== $expires_at ? ( $end && $end > time() ) : 'trial' !== $mode;
			$active = ! empty( $payload['premium'] ) && ( $proof > time() || $within );

			$state['active']     = $active;
			$state['mode']       = '' === $mode ? 'license' : $mode;
			$state['plan']       = (string) ( $payload['plan'] ?? '' );
			$state['status']     = $active ? (string) ( $payload['status'] ?? 'active' ) : 'needs_check';
			$state['expires_at'] = '' !== $expires_at ? $expires_at : null;
			$state['days_left']  = $end ? max( 0, (int) ceil( ( $end - time() ) / DAY_IN_SECONDS ) ) : null;
			$state['message']    = $active ? '' : 'A licença passou da data de vencimento ou ainda não foi confirmada. Clique em "Conferir agora".';
			$state['expired_at'] = $active ? 0 : $proof;
			return $state;
		}

		/**
		 * Plugins antigos no mesmo site: o cliente velho apaga a licença quando recebe um erro do
		 * servidor, mas aguenta "sem conexão". Aqui a falha passageira do servidor de licenças chega
		 * a ele como "sem conexão". Negativa de verdade passa intacta.
		 */
		public static function proteger_antigos(): void {
			if ( ! has_filter( 'http_response', array( __CLASS__, 'filtrar_resposta' ) ) ) {
				add_filter( 'http_response', array( __CLASS__, 'filtrar_resposta' ), 10, 3 );
			}
		}

		/** @param mixed $response @return mixed */
		public static function filtrar_resposta( $response, $args, $url ) {
			if ( is_wp_error( $response ) || ! preg_match( '#/mllh/v1/license/(validate|trial|activate)(?:[/?]|$)#', (string) $url, $m ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( self::is_outage( $code, $data ) || ( 'validate' === $m[1] && ( $code >= 400 || empty( $data['ok'] ) ) && ! self::is_denial( (string) ( $data['code'] ?? '' ) ) ) ) {
				return new WP_Error( 'http_request_failed', 'O servidor de licenças não respondeu agora.' );
			}
			return $response;
		}

		// ---------------------------------------------------------------- interno

		/** Códigos com que o License Hub nega uma licença. Todo o resto é falha passageira. */
		private static function is_denial( string $code ): bool {
			return 0 === strpos( $code, 'license_' ) || in_array( $code, array( 'not_activated', 'invalid_license', 'trial_expired' ), true );
		}

		/** Servidor fora do ar, em manutenção, sobrecarregado ou outra coisa respondendo no lugar dele. */
		private static function is_outage( int $code, $data ): bool {
			return $code >= 500 || 429 === $code || 408 === $code || ! is_array( $data );
		}

		private function label(): string {
			return (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}

		private function saved(): array {
			$v = get_option( $this->option, array() );
			return is_array( $v ) ? $v : array();
		}

		/** Guarda a última falha de conferência sem mexer na licença (aparece na tela). */
		private function note_refresh_error( WP_Error $error ): void {
			$saved = $this->saved();
			if ( ! $saved ) {
				return;
			}
			$saved['refresh_error'] = array(
				'code'    => (string) $error->get_error_code(),
				'message' => (string) $error->get_error_message(),
				'time'    => time(),
			);
			update_option( $this->option, $saved, false );
		}

		private function save_error( string $key, string $mode, string $code, string $message ): void {
			$saved = $this->saved();
			update_option(
				$this->option,
				array(
					'license_key' => $key,
					'mode'        => $mode,
					'token'       => '',
					'trial_used'  => ( ! empty( $saved['trial_used'] ) || 'trial' === $mode ) ? 1 : 0,
					'error'       => $code,
					'message'     => $message,
				),
				false
			);
		}

		/** @return array|WP_Error */
		private function store( string $key, array $resp, string $mode ) {
			$token = (string) ( $resp['token'] ?? '' );
			if ( ! $this->verify( $token ) ) {
				return new WP_Error( 'bad_signature', 'A resposta do servidor de licenças não pôde ser verificada.' );
			}
			$saved = $this->saved();
			update_option(
				$this->option,
				array(
					'license_key' => $key,
					'mode'        => $mode,
					'token'       => $token,
					'trial_used'  => ( ! empty( $saved['trial_used'] ) || 'trial' === $mode ) ? 1 : 0,
					'checked_at'  => time(),
				),
				false
			);
			return $this->state();
		}

		private function verify( string $token ): ?array {
			$parts = explode( '.', $token );
			if ( 2 !== count( $parts ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
				return null;
			}
			$json = $this->b64url( $parts[0] );
			$sig  = $this->b64url( $parts[1] );
			$pk   = base64_decode( $this->public_key, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( false === $pk || 32 !== strlen( $pk ) || 64 !== strlen( $sig ) ) {
				return null;
			}
			try {
				if ( ! sodium_crypto_sign_verify_detached( $sig, $json, $pk ) ) {
					return null;
				}
			} catch ( \Throwable $e ) {
				return null;
			}
			$data = json_decode( $json, true );
			if ( ! is_array( $data ) || ( $data['product'] ?? '' ) !== $this->product || ( $data['instance'] ?? '' ) !== $this->instance_id() ) {
				return null;
			}
			return $data;
		}

		private function b64url( string $s ): string {
			$d = base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			return false === $d ? '' : $d;
		}

		/** @return array|WP_Error */
		private function post( string $endpoint, array $body ) {
			$body = array_merge(
				array(
					'product'     => $this->product,
					'instance_id' => $this->instance_id(),
					'version'     => $this->version,
				),
				$body
			);
			$res  = wp_remote_post(
				$this->api_base . '/' . $endpoint,
				array(
					'timeout' => 15,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( $body ),
				)
			);
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'offline', 'O servidor de licenças não respondeu agora. Tente de novo mais tarde.' );
			}
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( self::is_outage( $code, $data ) ) {
				return new WP_Error( 'offline', 'O servidor de licenças não respondeu agora. Tente de novo mais tarde.' );
			}
			if ( $code >= 400 || empty( $data['ok'] ) ) {
				return new WP_Error( (string) ( $data['code'] ?? 'http_' . $code ), (string) ( $data['message'] ?? 'Erro do servidor de licenças.' ) );
			}
			return $data;
		}
	}

endif;
