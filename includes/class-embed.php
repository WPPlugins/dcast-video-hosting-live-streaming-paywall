<?php
/**
 * Front end: the [dcast_stream] / [dcast_video] shortcodes and the dcast-live/embed block.
 * Both print the embed markup the DCAST API returns for the item (GET /streams/:id/embed,
 * GET /videos/:id/embed); the plugin never writes its own player iframe.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DCAST_Live_Embed {

	/** A fresh copy is reused for this long, so a page view is not an API call. */
	private const FRESH_TTL = 10 * MINUTE_IN_SECONDS;

	/** The last good copy is shown to visitors while DCAST cannot be reached. */
	private const STALE_TTL = 7 * DAY_IN_SECONDS;

	public static function init(): void {
		add_shortcode( 'dcast_stream', array( __CLASS__, 'shortcode_stream' ) );
		add_shortcode( 'dcast_video', array( __CLASS__, 'shortcode_video' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
	}

	public static function register_block(): void {
		register_block_type(
			DCAST_LIVE_DIR . '/blocks/embed',
			array( 'render_callback' => array( __CLASS__, 'render_block' ) )
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'dcast-live-embed-editor-script', 'dcast-video-hosting-live-streaming-paywall' );
		}
	}

	public static function shortcode_stream( $atts ): string {
		$a = shortcode_atts(
			array(
				'id'         => '',
				'chat'       => 'no',
				'responsive' => 'yes',
				'width'      => '',
				'height'     => '',
			),
			$atts,
			'dcast_stream'
		);
		return self::render(
			'stream',
			(string) $a['id'],
			array(
				'chat'       => self::truthy( $a['chat'] ),
				'responsive' => self::truthy( $a['responsive'] ),
				'width'      => absint( $a['width'] ),
				'height'     => absint( $a['height'] ),
			)
		);
	}

	public static function shortcode_video( $atts ): string {
		$a = shortcode_atts(
			array(
				'id'         => '',
				'responsive' => 'yes',
				'width'      => '',
				'height'     => '',
			),
			$atts,
			'dcast_video'
		);
		return self::render(
			'video',
			(string) $a['id'],
			array(
				'responsive' => self::truthy( $a['responsive'] ),
				'width'      => absint( $a['width'] ),
				'height'     => absint( $a['height'] ),
			)
		);
	}

	public static function render_block( array $attributes ): string {
		$kind = ( $attributes['kind'] ?? 'stream' ) === 'video' ? 'video' : 'stream';
		return self::render(
			$kind,
			(string) ( $attributes['itemId'] ?? '' ),
			array(
				'chat'       => 'stream' === $kind && ! empty( $attributes['chat'] ),
				'responsive' => ! isset( $attributes['responsive'] ) || (bool) $attributes['responsive'],
			)
		);
	}

	/** Block markup for an item, used by the admin "insert into post" actions. */
	public static function block_markup( string $kind, string $id ): string {
		$attrs = array(
			'kind'   => 'video' === $kind ? 'video' : 'stream',
			'itemId' => $id,
		);
		return '<!-- wp:dcast-live/embed ' . wp_json_encode( $attrs ) . ' /-->';
	}

	public static function shortcode_text( string $kind, string $id ): string {
		return sprintf( '[%s id="%s"]', 'video' === $kind ? 'dcast_video' : 'dcast_stream', $id );
	}

	/**
	 * @param array{chat?:bool,responsive?:bool,width?:int,height?:int} $opts
	 */
	public static function render( string $kind, string $id, array $opts ): string {
		$id = trim( $id );
		if ( '' === $id || ! DCAST_Live_Api_Client::is_valid_id( $id ) ) {
			return self::editor_notice(
				DCAST_Live_Api_Client::error_result( 400, 'BAD_REQUEST', __( 'The DCAST block or shortcode has no valid id.', 'dcast-video-hosting-live-streaming-paywall' ), DCAST_Live_Settings::help_links(), 'id' )['error']
			);
		}

		$width  = (int) ( $opts['width'] ?? 0 );
		$height = (int) ( $opts['height'] ?? 0 );
		$cache  = self::cache_key( $kind, $id, $width, $height );

		$data = get_transient( $cache );
		if ( ! is_array( $data ) ) {
			$client = DCAST_Live_Api_Client::from_settings();
			$result = 'video' === $kind ? $client->video_embed( $id, $width, $height ) : $client->stream_embed( $id, $width, $height );
			if ( ! $result['ok'] || ! is_array( $result['data'] ) ) {
				$stale = get_transient( $cache . '_s' );
				if ( is_array( $stale ) && ! current_user_can( 'edit_posts' ) ) {
					$data = $stale;
				} else {
					return self::editor_notice( $result['ok'] ? DCAST_Live_Api_Client::error_result( 200, 'BAD_RESPONSE', 'Empty embed answer' )['error'] : $result['error'] );
				}
			} else {
				$data = $result['data'];
				set_transient( $cache, $data, self::FRESH_TTL );
				set_transient( $cache . '_s', $data, self::STALE_TTL );
			}
		}

		$responsive = ! empty( $opts['responsive'] );
		$player     = (string) ( $responsive ? ( $data['responsive'] ?? $data['iframe'] ?? '' ) : ( $data['iframe'] ?? '' ) );
		$html       = '<div class="dcast-live-player">' . $player . '</div>';
		if ( 'stream' === $kind && ! empty( $opts['chat'] ) && ! empty( $data['chat']['iframe'] ) ) {
			$html .= '<div class="dcast-live-chat">' . (string) $data['chat']['iframe'] . '</div>';
		}

		return '<div class="dcast-live-embed dcast-live-embed--' . esc_attr( $kind ) . '">' . self::kses_embed( $html ) . '</div>';
	}

	/**
	 * The API's markup is a <div> box and <iframe> elements with inline styles. Everything
	 * else (scripts, event handlers, other tags) is stripped, and iframe src must be https.
	 */
	public static function kses_embed( string $html ): string {
		$allowed = array(
			'div'    => array(
				'class' => true,
				'style' => true,
			),
			'iframe' => array(
				'src'             => true,
				'width'           => true,
				'height'          => true,
				'frameborder'     => true,
				'allow'           => true,
				'allowfullscreen' => true,
				'style'           => true,
				'title'           => true,
				'loading'         => true,
				'referrerpolicy'  => true,
			),
		);
		$css = static function ( $props ) {
			return array_unique( array_merge( (array) $props, array( 'position', 'top', 'left', 'width', 'height', 'max-width', 'padding-bottom', 'border', 'border-radius', 'overflow', 'aspect-ratio' ) ) );
		};
		add_filter( 'safe_style_css', $css );
		$out = wp_kses( $html, $allowed, array( 'https' ) );
		remove_filter( 'safe_style_css', $css );
		return $out;
	}

	/** Errors are shown only to people who can edit the page; visitors see nothing. */
	private static function editor_notice( array $error ): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return '<div class="dcast-live-error" style="border:1px solid #d63638;padding:12px;margin:12px 0;">'
			. self::error_html( $error )
			. '</div>';
	}

	/** One error as HTML: message, then what to do. Shared with the admin screens. */
	public static function error_html( array $error ): string {
		$out = '<p><strong>' . esc_html__( 'DCAST:', 'dcast-video-hosting-live-streaming-paywall' ) . '</strong> ' . esc_html( (string) ( $error['message'] ?? '' ) );
		if ( ! empty( $error['code'] ) ) {
			$out .= ' <code>' . esc_html( (string) $error['code'] ) . '</code>';
		}
		$out .= '</p>';
		if ( ! empty( $error['howToFix'] ) ) {
			$out .= '<p>' . make_clickable( esc_html( (string) $error['howToFix'] ) ) . '</p>';
		}
		if ( ! empty( $error['retryAfter'] ) ) {
			/* translators: %d: seconds to wait. */
			$out .= '<p>' . esc_html( sprintf( __( 'Try again in %d seconds.', 'dcast-video-hosting-live-streaming-paywall' ), (int) $error['retryAfter'] ) ) . '</p>';
		}
		if ( ! empty( $error['requestId'] ) ) {
			/* translators: %s: request id for DCAST support. */
			$out .= '<p><small>' . esc_html( sprintf( __( 'Request id: %s', 'dcast-video-hosting-live-streaming-paywall' ), (string) $error['requestId'] ) ) . '</small></p>';
		}
		return $out;
	}

	/** The account is part of the cache key, so a new key or address never shows another account's player. */
	private static function cache_key( string $kind, string $id, int $width, int $height ): string {
		$account = substr( hash( 'sha256', DCAST_Live_Settings::api_base() . '|' . DCAST_Live_Settings::api_key() ), 0, 10 );
		return 'dcast_live_e_' . md5( $account . '|' . $kind . '|' . $id . '|' . $width . 'x' . $height );
	}

	private static function truthy( $v ): bool {
		return in_array( strtolower( (string) $v ), array( '1', 'yes', 'true', 'on' ), true );
	}
}
