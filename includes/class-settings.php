<?php
/**
 * Plugin settings: the Partner API key and the two DCAST addresses.
 *
 * The key is stored with the options API (not autoloaded) and is never printed back:
 * the settings form only says whether a key is saved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DCAST_Live_Settings {

	public const OPT_KEY     = 'dcast_live_api_key';
	public const OPT_BASE    = 'dcast_live_api_base';
	public const OPT_CABINET = 'dcast_live_cabinet_url';
	public const GROUP       = 'dcast_live';
	public const PAGE        = 'dcast-live-settings';

	/** Defaults; a site may override them in Settings or with the DCAST_LIVE_API_BASE / DCAST_LIVE_CABINET_URL constants. */
	public const DEFAULT_BASE    = 'https://api.dcast.pro/api/v1';
	public const DEFAULT_CABINET = 'https://dcast.tv';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	public static function register(): void {
		register_setting(
			self::GROUP,
			self::OPT_KEY,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_key' ),
				'show_in_rest'      => false,
				'default'           => '',
			)
		);
		register_setting(
			self::GROUP,
			self::OPT_BASE,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_base' ),
				'show_in_rest'      => false,
				'default'           => self::DEFAULT_BASE,
			)
		);
		register_setting(
			self::GROUP,
			self::OPT_CABINET,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_cabinet' ),
				'show_in_rest'      => false,
				'default'           => self::DEFAULT_CABINET,
			)
		);
	}

	public static function api_key(): string {
		return (string) get_option( self::OPT_KEY, '' );
	}

	public static function api_base(): string {
		if ( defined( 'DCAST_LIVE_API_BASE' ) && is_string( DCAST_LIVE_API_BASE ) && '' !== DCAST_LIVE_API_BASE ) {
			return rtrim( DCAST_LIVE_API_BASE, '/' );
		}
		$v = (string) get_option( self::OPT_BASE, '' );
		return rtrim( '' !== $v ? $v : self::DEFAULT_BASE, '/' );
	}

	public static function cabinet_url(): string {
		if ( defined( 'DCAST_LIVE_CABINET_URL' ) && is_string( DCAST_LIVE_CABINET_URL ) && '' !== DCAST_LIVE_CABINET_URL ) {
			return rtrim( DCAST_LIVE_CABINET_URL, '/' );
		}
		$v = (string) get_option( self::OPT_CABINET, '' );
		return rtrim( '' !== $v ? $v : self::DEFAULT_CABINET, '/' );
	}

	/** Links the error advice points to. */
	public static function help_links(): array {
		$cabinet = self::cabinet_url();
		return array(
			'keys'     => $cabinet . '/settings?tab=api',
			'pricing'  => $cabinet . '/pricing',
			'settings' => admin_url( 'admin.php?page=' . self::PAGE ),
		);
	}

	/**
	 * An empty field keeps the saved key (the form never shows it); the "forget" box removes it.
	 * WordPress runs this twice on the first save (update_option -> add_option), so it must
	 * accept its own output.
	 */
	public static function sanitize_key( $value ): string {
		$old = self::api_key();
		// options.php already checked the settings nonce before sanitizing.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_POST['dcast_live_forget_key'] ) ) {
			return '';
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return $old;
		}
		if ( ! preg_match( '/^pk_[A-Za-z0-9_\-]{8,256}$/', $value ) ) {
			add_settings_error( self::OPT_KEY, 'dcast_live_bad_key', __( 'This is not a DCAST API key: it starts with pk_. The saved key was kept.', 'dcast-video-hosting-live-streaming-paywall' ) );
			return $old;
		}
		return $value;
	}

	public static function sanitize_base( $value ): string {
		return self::sanitize_address( $value, self::DEFAULT_BASE, self::OPT_BASE );
	}

	public static function sanitize_cabinet( $value ): string {
		return self::sanitize_address( $value, self::DEFAULT_CABINET, self::OPT_CABINET );
	}

	private static function sanitize_address( $value, string $default, string $option ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return $default;
		}
		$url    = esc_url_raw( $value, array( 'https', 'http' ) );
		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		$local  = in_array( $host, array( 'localhost', '127.0.0.1' ), true );
		if ( '' === $url || '' === $host || ( 'https' !== $scheme && ! $local ) ) {
			add_settings_error( $option, 'dcast_live_bad_url', __( 'The address must start with https://. The previous address was kept.', 'dcast-video-hosting-live-streaming-paywall' ) );
			$old = (string) get_option( $option, '' );
			return '' !== $old ? $old : $default;
		}
		return rtrim( $url, '/' );
	}

	/**
	 * Is this site's host covered by the account's embed allowlist? An empty list means every site.
	 * Mirrors hostMatchesEmbedDomain in the DCAST backend (lib/creator-embed-domains.js): a plain
	 * entry matches the host with or without "www.", "*.example.com" matches subdomains only, and
	 * an "http://" marker is a scheme flag, not part of the host. Pure, unit-tested.
	 */
	public static function host_allowed( string $host, array $allowlist ): bool {
		$host = strtolower( rtrim( $host, '.' ) );
		if ( ! $allowlist ) {
			return true;
		}
		$no_www = static fn( string $h ): string => str_starts_with( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		foreach ( $allowlist as $entry ) {
			$entry = strtolower( trim( (string) $entry ) );
			$entry = (string) preg_replace( '#^https?://#', '', $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( str_starts_with( $entry, '*.' ) ) {
				$suffix = substr( $entry, 1 );
				if ( strlen( $host ) > strlen( $suffix ) && str_ends_with( $host, $suffix ) ) {
					return true;
				}
				continue;
			}
			if ( $no_www( $host ) === $no_www( $entry ) ) {
				return true;
			}
		}
		return false;
	}
}
