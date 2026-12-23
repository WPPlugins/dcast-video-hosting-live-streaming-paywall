<?php
/**
 * The plugin's WordPress REST routes: the block editor's list of streams and videos, and the
 * three steps of "Upload to DCAST" (get a signed upload address, read the video's status,
 * cancel an upload this user started). Every DCAST call runs on the server, so the API key
 * never reaches the browser; the browser only ever holds the one-video upload address.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DCAST_Live_Rest {

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/** Remembered per user for a day: the videos this user started uploading and may still cancel. */
	private const STARTED_KEY = 'dcast_live_started_uploads';

	/** Who may upload: the WordPress capability for adding media, changeable with the dcast_live_upload_capability filter. */
	public static function upload_capability(): string {
		return (string) apply_filters( 'dcast_live_upload_capability', 'upload_files' );
	}

	public static function can_upload(): bool {
		return current_user_can( self::upload_capability() );
	}

	public static function routes(): void {
		$id_arg = array(
			'type'    => 'string',
			'pattern' => '^[A-Za-z0-9_-]{1,64}$',
		);
		register_rest_route(
			'dcast-live/v1',
			'/uploads',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'start_upload' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array(
					'title'      => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'fileName'   => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_file_name',
					),
					'fileSize'   => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'visibility' => array(
						'type'    => 'string',
						'enum'    => array( 'PUBLIC', 'LINK_ONLY' ),
						'default' => 'PUBLIC',
					),
				),
			)
		);
		register_rest_route(
			'dcast-live/v1',
			'/videos/(?P<id>[A-Za-z0-9_-]{1,64})/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'video_status' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array( 'id' => $id_arg ),
			)
		);
		register_rest_route(
			'dcast-live/v1',
			'/uploads/(?P<id>[A-Za-z0-9_-]{1,64})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'cancel_upload' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array( 'id' => $id_arg ),
			)
		);
		register_rest_route(
			'dcast-live/v1',
			'/items',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'items' ),
				'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
				'args'                => array(
					'kind'   => array(
						'type'    => 'string',
						'enum'    => array( 'stream', 'video' ),
						'default' => 'stream',
					),
					'page'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'search' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public static function items( WP_REST_Request $request ) {
		$kind   = (string) $request['kind'];
		$page   = (int) $request['page'];
		$client = DCAST_Live_Api_Client::from_settings();
		$result = 'video' === $kind
			? $client->list_videos( $page, 50, (string) $request['search'] )
			: $client->list_streams( $page, 50 );

		if ( ! $result['ok'] ) {
			return self::to_wp_error( $result['error'] );
		}

		return rest_ensure_response( self::to_items( $kind, (array) $result['data'] ) );
	}

	/** Step 1: the video is created in DCAST and the browser gets only its signed upload address. */
	public static function start_upload( WP_REST_Request $request ) {
		$name  = (string) $request['fileName'];
		$title = trim( (string) $request['title'] );
		if ( '' === $title ) {
			$title = (string) preg_replace( '/\.[A-Za-z0-9]{1,5}$/', '', $name );
		}
		$result = DCAST_Live_Api_Client::from_settings()->create_upload( $title, $name, (int) $request['fileSize'], (string) $request['visibility'] );
		if ( ! $result['ok'] ) {
			return self::to_wp_error( $result['error'] );
		}
		$ticket = self::to_upload_ticket( (array) $result['data'] );
		if ( null === $ticket ) {
			return new WP_Error( 'dcast_live_bad_response', __( 'DCAST did not return an upload address.', 'dcast-video-hosting-live-streaming-paywall' ), array( 'status' => 502 ) );
		}
		self::remember_started( $ticket['videoId'] );
		return rest_ensure_response( $ticket );
	}

	public static function video_status( WP_REST_Request $request ) {
		$id     = (string) $request['id'];
		$result = DCAST_Live_Api_Client::from_settings()->video_status( $id );
		if ( ! $result['ok'] ) {
			return self::to_wp_error( $result['error'] );
		}
		$status = self::to_status( (array) $result['data'] );
		if ( in_array( $status['status'], array( 'READY', 'FAILED' ), true ) ) {
			self::forget_started( $id );
		}
		if ( 'READY' === $status['status'] && current_user_can( 'edit_posts' ) ) {
			// Lets the upload screen offer "New post with this video" through the same nonce-checked handler as the list.
			$status['insertNonce'] = wp_create_nonce( 'dcast_live_insert_video_' . $id );
		}
		return rest_ensure_response( $status );
	}

	/**
	 * Cancel: deletes the DCAST video of an upload this same user started from this site and that
	 * has not finished. Any other video of the account is refused here, whoever asks.
	 */
	public static function cancel_upload( WP_REST_Request $request ) {
		$id = (string) $request['id'];
		if ( ! in_array( $id, self::started(), true ) ) {
			return new WP_Error( 'dcast_live_not_your_upload', __( 'Only an unfinished upload you started on this site can be cancelled here.', 'dcast-video-hosting-live-streaming-paywall' ), array( 'status' => 403 ) );
		}
		$client = DCAST_Live_Api_Client::from_settings();
		$result = $client->video_status( $id );
		if ( $result['ok'] ) {
			if ( in_array( self::to_status( (array) $result['data'] )['status'], array( 'PROCESSING', 'READY' ), true ) ) {
				return new WP_Error( 'dcast_live_already_uploaded', __( 'This video is already uploaded, so it is kept. Delete it in DCAST if you do not need it.', 'dcast-video-hosting-live-streaming-paywall' ), array( 'status' => 409 ) );
			}
			$result = $client->delete_video( $id );
		}
		if ( ! $result['ok'] && 404 !== (int) $result['error']['status'] ) {
			return self::to_wp_error( $result['error'] );
		}
		self::forget_started( $id );
		return rest_ensure_response( array( 'cancelled' => true ) );
	}

	private static function to_wp_error( array $e ): WP_Error {
		$status = $e['status'] >= 400 && $e['status'] < 600 ? (int) $e['status'] : 502;
		return new WP_Error(
			'dcast_live_' . strtolower( (string) $e['code'] ),
			(string) $e['message'],
			array(
				'status'     => $status,
				'howToFix'   => $e['howToFix'],
				'requestId'  => $e['requestId'],
				'retryAfter' => $e['retryAfter'] ?? null,
			)
		);
	}

	private static function started(): array {
		$list = get_user_meta( get_current_user_id(), self::STARTED_KEY, true );
		if ( ! is_array( $list ) ) {
			return array();
		}
		$now = time();
		return array_keys( array_filter( $list, static fn( $at ) => is_int( $at ) && $at > $now - DAY_IN_SECONDS ) );
	}

	private static function remember_started( string $id ): void {
		$list = get_user_meta( get_current_user_id(), self::STARTED_KEY, true );
		$list = is_array( $list ) ? $list : array();
		$now  = time();
		$list = array_filter( $list, static fn( $at ) => is_int( $at ) && $at > $now - DAY_IN_SECONDS );
		$list[ $id ] = $now;
		update_user_meta( get_current_user_id(), self::STARTED_KEY, array_slice( $list, -50, null, true ) );
	}

	private static function forget_started( string $id ): void {
		$list = get_user_meta( get_current_user_id(), self::STARTED_KEY, true );
		if ( is_array( $list ) && isset( $list[ $id ] ) ) {
			unset( $list[ $id ] );
			update_user_meta( get_current_user_id(), self::STARTED_KEY, $list );
		}
	}

	/**
	 * Reduces the answer of POST /videos/upload to what the browser needs. Pure, unit-tested.
	 * Null when the answer has no usable video id or no http(s) upload address.
	 */
	public static function to_upload_ticket( array $data ): ?array {
		$id  = (string) ( $data['video']['id'] ?? '' );
		$url = (string) ( $data['upload']['url'] ?? '' );
		if ( ! DCAST_Live_Api_Client::is_valid_id( $id ) || ! preg_match( '#^https?://[^/\s]+/\S+$#', $url ) ) {
			return null;
		}
		$chunk = (int) ( $data['upload']['chunkSize'] ?? 0 );
		return array(
			'videoId'     => $id,
			'uploadUrl'   => $url,
			'chunkSize'   => self::chunk_bytes( $chunk ),
			'maxFileSize' => (int) ( $data['upload']['maxFileSize'] ?? 0 ),
			'expiresAt'   => (string) ( $data['upload']['expiresAt'] ?? '' ),
		);
	}

	/**
	 * Size of one PUT: the API's recommendation, at most 32 MiB so a retry after a dropped
	 * connection resends little; the dcast_live_upload_chunk_bytes filter may lower it (not below 1 MiB).
	 */
	private static function chunk_bytes( int $recommended ): int {
		$cap   = 32 * 1024 * 1024;
		$bytes = $recommended > 0 ? min( $recommended, $cap ) : $cap;
		if ( function_exists( 'apply_filters' ) ) {
			$bytes = (int) apply_filters( 'dcast_live_upload_chunk_bytes', $bytes );
		}
		return max( 1024 * 1024, min( $cap, $bytes ) );
	}

	/** Reduces GET /videos/:id/status to status and progress. Pure, unit-tested. */
	public static function to_status( array $data ): array {
		$status = strtoupper( (string) ( $data['status'] ?? '' ) );
		if ( ! in_array( $status, array( 'PENDING', 'UPLOADING', 'PROCESSING', 'READY', 'FAILED' ), true ) ) {
			$status = 'PENDING';
		}
		return array(
			'status'   => $status,
			'progress' => max( 0, min( 100, (int) round( (float) ( $data['progress'] ?? 0 ) ) ) ),
		);
	}

	/** Reduces a list answer to what the picker shows. Pure, unit-tested. */
	public static function to_items( string $kind, array $data ): array {
		$rows  = (array) ( 'video' === $kind ? ( $data['videos'] ?? array() ) : ( $data['streams'] ?? array() ) );
		$items = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || ! is_string( $row['id'] ) ) {
				continue;
			}
			$thumb   = 'video' === $kind ? ( $row['thumbnails']['default'] ?? null ) : ( $row['thumbnails']['latest'] ?? null );
			$items[] = array(
				'id'        => $row['id'],
				'title'     => (string) ( $row['title'] ?? '' ),
				'status'    => (string) ( $row['status'] ?? '' ),
				'thumbnail' => is_string( $thumb ) ? $thumb : null,
				'createdAt' => (string) ( $row['createdAt'] ?? '' ),
			);
		}
		$p = (array) ( $data['pagination'] ?? array() );
		return array(
			'items'      => $items,
			'pagination' => array(
				'page'  => (int) ( $p['page'] ?? 1 ),
				'pages' => max( 1, (int) ( $p['pages'] ?? ( isset( $p['total'], $p['limit'] ) && $p['limit'] > 0 ? (int) ceil( $p['total'] / $p['limit'] ) : 1 ) ) ),
				'total' => (int) ( $p['total'] ?? count( $items ) ),
			),
		);
	}
}
