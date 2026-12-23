<?php
/**
 * DCAST Partner API client: the only place this plugin talks to DCAST.
 *
 * Every call returns one shape:
 *   [ 'ok' => true,  'data' => mixed ]
 *   [ 'ok' => false, 'error' => [ status, code, message, field, howToFix, requestId, retryAfter ] ]
 * The API key travels only in the Authorization header of server-side requests;
 * it never reaches the browser.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DCAST_Live_Api_Client {

	private const TIMEOUT = 20;

	/** Ids the API hands out are cuid/uuid-like; anything else is refused before a request is made. */
	private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

	private string $base;
	private string $key;
	private array $links;

	public function __construct( string $base, string $key, array $links = array() ) {
		$this->base  = rtrim( $base, '/' );
		$this->key   = $key;
		$this->links = $links;
	}

	public static function from_settings(): self {
		return new self( DCAST_Live_Settings::api_base(), DCAST_Live_Settings::api_key(), DCAST_Live_Settings::help_links() );
	}

	public static function is_valid_id( string $id ): bool {
		return 1 === preg_match( self::ID_PATTERN, $id );
	}

	public function has_key(): bool {
		return '' !== $this->key;
	}

	public function me(): array {
		return $this->request( 'GET', '/me' );
	}

	public function list_streams( int $page = 1, int $limit = 20 ): array {
		return $this->request( 'GET', '/streams', array( 'page' => max( 1, $page ), 'limit' => min( 100, max( 1, $limit ) ) ) );
	}

	public function list_videos( int $page = 1, int $limit = 20, string $search = '' ): array {
		return $this->request(
			'GET',
			'/videos',
			array(
				'page'   => max( 1, $page ),
				'limit'  => min( 100, max( 1, $limit ) ),
				'search' => $search,
			)
		);
	}

	/**
	 * @param string $visibility PUBLIC or LINK_ONLY (the two that play for site visitors without a DCAST sign-in).
	 */
	public function create_stream( string $title, string $visibility, string $idempotency_key ): array {
		return $this->request(
			'POST',
			'/streams',
			array(),
			array(
				'title'      => $title,
				'visibility' => $visibility,
				'protocol'   => 'RTMP',
			),
			array( 'Idempotency-Key' => $idempotency_key )
		);
	}

	/**
	 * Step 1 of the direct upload (POST /videos/upload): creates the video and returns a signed,
	 * one-video, one-hour upload address. The bytes then go from the browser to that address;
	 * the API key itself never leaves this server.
	 *
	 * @param string $visibility PUBLIC or LINK_ONLY.
	 */
	public function create_upload( string $title, string $file_name, int $file_size, string $visibility ): array {
		return $this->request(
			'POST',
			'/videos/upload',
			array(),
			array(
				'title'      => $title,
				'fileName'   => $file_name,
				'fileSize'   => max( 0, $file_size ),
				'visibility' => $visibility,
			)
		);
	}

	public function video_status( string $id ): array {
		if ( ! self::is_valid_id( $id ) ) {
			return self::error_result( 400, 'BAD_REQUEST', __( 'The id is not a DCAST id.', 'dcast-video-hosting-live-streaming-paywall' ), $this->links, 'id' );
		}
		return $this->request( 'GET', '/videos/' . rawurlencode( $id ) . '/status' );
	}

	public function delete_video( string $id ): array {
		if ( ! self::is_valid_id( $id ) ) {
			return self::error_result( 400, 'BAD_REQUEST', __( 'The id is not a DCAST id.', 'dcast-video-hosting-live-streaming-paywall' ), $this->links, 'id' );
		}
		return $this->request( 'DELETE', '/videos/' . rawurlencode( $id ) );
	}

	public function stream_embed( string $id, int $width = 0, int $height = 0 ): array {
		return $this->embed( 'streams', $id, $width, $height );
	}

	public function video_embed( string $id, int $width = 0, int $height = 0 ): array {
		return $this->embed( 'videos', $id, $width, $height );
	}

	/** Replaces the whole account list of sites that may show the player (PATCH /me/embed-allowlist). */
	public function set_embed_allowlist( array $domains ): array {
		return $this->request( 'PATCH', '/me/embed-allowlist', array(), array( 'domains' => array_values( $domains ) ) );
	}

	private function embed( string $collection, string $id, int $width, int $height ): array {
		if ( ! self::is_valid_id( $id ) ) {
			return self::error_result( 400, 'BAD_REQUEST', __( 'The id is not a DCAST id.', 'dcast-video-hosting-live-streaming-paywall' ), $this->links, 'id' );
		}
		$query = array();
		if ( $width > 0 ) {
			$query['width'] = min( 4096, $width );
		}
		if ( $height > 0 ) {
			$query['height'] = min( 4096, $height );
		}
		return $this->request( 'GET', '/' . $collection . '/' . rawurlencode( $id ) . '/embed', $query );
	}

	public function request( string $method, string $path, array $query = array(), ?array $body = null, array $headers = array() ): array {
		if ( ! $this->has_key() ) {
			return self::error_result( 0, 'NO_KEY', __( 'No DCAST API key is saved on this site yet.', 'dcast-video-hosting-live-streaming-paywall' ), $this->links );
		}

		$url   = $this->base . $path;
		$query = array_filter( $query, static fn( $v ) => null !== $v && '' !== $v );
		if ( $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		$request_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : '';
		$args       = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'dcast-live-wordpress/' . DCAST_LIVE_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
			'headers'     => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->key,
					'Accept'        => 'application/json',
					'X-DCAST-Request-Id' => $request_id,
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$result                       = self::error_result( 0, 'API_UNREACHABLE', __( 'DCAST API is unreachable right now.', 'dcast-video-hosting-live-streaming-paywall' ), $this->links );
			$result['error']['requestId'] = $request_id;
			return $result;
		}

		$answered_id = (string) wp_remote_retrieve_header( $response, 'x-dcast-request-id' );
		return self::parse_response(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_body( $response ),
			'' !== $answered_id ? $answered_id : $request_id,
			(string) wp_remote_retrieve_header( $response, 'retry-after' ),
			$this->links
		);
	}

	/**
	 * Turns an HTTP answer of the Partner API into the plugin's result shape. Pure: no I/O,
	 * so it is unit-tested without WordPress (tests/run-tests.php).
	 *
	 * Most errors are { success:false, error:{ code, message, field? } }; the per-IP limiters
	 * answer { error:"Too many requests", retryAfter } and the checkout origin lock
	 * { success:false, error:"origin_not_allowed" }.
	 */
	public static function parse_response( int $status, string $body, string $request_id = '', string $retry_after = '', array $links = array() ): array {
		$json = json_decode( $body, true );
		$ok   = $status >= 200 && $status < 300;

		if ( $ok && is_array( $json ) && ( $json['success'] ?? true ) !== false ) {
			return array(
				'ok'   => true,
				'data' => array_key_exists( 'data', $json ) ? $json['data'] : $json,
			);
		}
		if ( $ok && ! is_array( $json ) ) {
			return self::error_result( $status, 'BAD_RESPONSE', __( 'The answer is not DCAST API JSON.', 'dcast-video-hosting-live-streaming-paywall' ), $links, '', $request_id );
		}

		$raw  = is_array( $json ) ? ( $json['error'] ?? null ) : null;
		$err  = is_array( $raw ) ? $raw : array();
		$top  = is_array( $json ) && isset( $json['code'] ) && is_string( $json['code'] ) && preg_match( '/^[A-Z][A-Z0-9_]+$/', $json['code'] ) ? $json['code'] : '';
		$code = isset( $err['code'] ) && is_string( $err['code'] ) && '' !== $err['code']
			? $err['code']
			: ( is_string( $raw ) && preg_match( '/^[a-z_]+$/', $raw ) ? $raw : ( '' !== $top ? $top : 'HTTP_' . $status ) );
		$message = isset( $err['message'] ) && is_string( $err['message'] ) && '' !== $err['message']
			? $err['message']
			: ( is_string( $raw ) && '' !== $raw ? $raw : sprintf( 'Request failed with HTTP %d', $status ) );
		$field   = isset( $err['field'] ) && is_string( $err['field'] ) ? $err['field'] : '';

		$result = self::error_result( $status, $code, $message, $links, $field, $request_id );

		$own_fix = $err['howToFix'] ?? ( is_array( $json ) ? ( $json['howToFix'] ?? null ) : null );
		if ( is_string( $own_fix ) && '' !== trim( $own_fix ) ) {
			$result['error']['howToFix'] = $own_fix;
		}

		$retry = $err['retryAfter'] ?? ( is_array( $json ) ? ( $json['retryAfter'] ?? null ) : null );
		if ( null === $retry && '' !== $retry_after ) {
			$retry = $retry_after;
		}
		if ( null !== $retry && is_numeric( $retry ) ) {
			$result['error']['retryAfter'] = (int) $retry;
		}
		return $result;
	}

	public static function error_result( int $status, string $code, string $message, array $links = array(), string $field = '', string $request_id = '' ): array {
		return array(
			'ok'    => false,
			'error' => array(
				'status'     => $status,
				'code'       => $code,
				'message'    => $message,
				'field'      => $field,
				'howToFix'   => DCAST_Live_Error_Hints::hint_for( $code, $status, $message, $links, $field ),
				'requestId'  => $request_id,
				'retryAfter' => null,
			),
		);
	}
}
