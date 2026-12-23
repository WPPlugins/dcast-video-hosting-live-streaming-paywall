<?php
/**
 * WordPress admin: the DCAST screen (create a stream, list streams and videos, put one into
 * a post with one click), the upload screen (a video file from this computer straight into
 * the DCAST account) and the settings screen (API key, addresses, connection check,
 * "allow this site" for the account's embed allowlist).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DCAST_Live_Admin {

	private const PAGE_MAIN = 'dcast-live';

	private const PAGE_UPLOAD = 'dcast-live-upload';

	/** Visibilities offered on create: the two that play for site visitors without a DCAST sign-in. */
	private const VISIBILITIES = array( 'PUBLIC', 'LINK_ONLY' );

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_dcast_live_create_stream', array( __CLASS__, 'handle_create_stream' ) );
		add_action( 'admin_post_dcast_live_insert', array( __CLASS__, 'handle_insert' ) );
		add_action( 'admin_post_dcast_live_allow_site', array( __CLASS__, 'handle_allow_site' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DCAST_LIVE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu(): void {
		add_menu_page( 'DCAST', 'DCAST', 'edit_posts', self::PAGE_MAIN, array( __CLASS__, 'render_main' ), 'dashicons-video-alt3', 26 );
		add_submenu_page( self::PAGE_MAIN, __( 'Streams and videos', 'dcast-video-hosting-live-streaming-paywall' ), __( 'Streams and videos', 'dcast-video-hosting-live-streaming-paywall' ), 'edit_posts', self::PAGE_MAIN, array( __CLASS__, 'render_main' ) );
		add_submenu_page( self::PAGE_MAIN, __( 'Upload to DCAST', 'dcast-video-hosting-live-streaming-paywall' ), __( 'Upload video', 'dcast-video-hosting-live-streaming-paywall' ), DCAST_Live_Rest::upload_capability(), self::PAGE_UPLOAD, array( __CLASS__, 'render_upload' ) );
		add_submenu_page( self::PAGE_MAIN, __( 'DCAST settings', 'dcast-video-hosting-live-streaming-paywall' ), __( 'Settings', 'dcast-video-hosting-live-streaming-paywall' ), 'manage_options', DCAST_Live_Settings::PAGE, array( __CLASS__, 'render_settings' ) );
	}

	public static function enqueue( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::PAGE_UPLOAD ) ) {
			return;
		}
		wp_enqueue_script( 'dcast-live-upload', plugins_url( 'admin/upload.js', DCAST_LIVE_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), DCAST_LIVE_VERSION, true );
		wp_set_script_translations( 'dcast-live-upload', 'dcast-video-hosting-live-streaming-paywall', DCAST_LIVE_DIR . '/languages' );
		wp_localize_script(
			'dcast-live-upload',
			'dcastLiveUpload',
			array(
				'adminPost' => admin_url( 'admin-post.php' ),
				'videosUrl' => admin_url( 'admin.php?page=' . self::PAGE_MAIN . '&tab=videos' ),
			)
		);
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . DCAST_Live_Settings::PAGE ) ) . '">' . esc_html__( 'Settings', 'dcast-video-hosting-live-streaming-paywall' ) . '</a>' );
		return $links;
	}

	/* ------------------------------------------------------------------ main screen */

	public static function render_main(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		// Read-only navigation parameters; every action goes through a nonce-checked admin-post handler.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab    = isset( $_GET['tab'] ) && 'videos' === $_GET['tab'] ? 'videos' : 'streams';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable

		$client = DCAST_Live_Api_Client::from_settings();

		echo '<div class="wrap"><h1>' . esc_html__( 'DCAST streams and videos', 'dcast-video-hosting-live-streaming-paywall' ) . '</h1>';
		self::render_flash();

		if ( ! $client->has_key() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Connect your DCAST account first: save your API key on the settings page.', 'dcast-video-hosting-live-streaming-paywall' ) . ' ';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . DCAST_Live_Settings::PAGE ) ) . '">' . esc_html__( 'Open settings', 'dcast-video-hosting-live-streaming-paywall' ) . '</a>';
			} else {
				esc_html_e( 'Ask a site administrator to do it.', 'dcast-video-hosting-live-streaming-paywall' );
			}
			echo '</p></div></div>';
			return;
		}

		if ( current_user_can( 'manage_options' ) ) {
			self::render_create_form();
		}

		$base = admin_url( 'admin.php?page=' . self::PAGE_MAIN );
		echo '<h2 class="nav-tab-wrapper">';
		printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( $base ), 'streams' === $tab ? ' nav-tab-active' : '', esc_html__( 'Streams', 'dcast-video-hosting-live-streaming-paywall' ) );
		printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( add_query_arg( 'tab', 'videos', $base ) ), 'videos' === $tab ? ' nav-tab-active' : '', esc_html__( 'Videos', 'dcast-video-hosting-live-streaming-paywall' ) );
		echo '</h2>';

		if ( 'videos' === $tab ) {
			echo '<form method="get" style="margin:12px 0;"><input type="hidden" name="page" value="' . esc_attr( self::PAGE_MAIN ) . '"><input type="hidden" name="tab" value="videos">';
			echo '<input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search videos', 'dcast-video-hosting-live-streaming-paywall' ) . '"> ';
			submit_button( __( 'Search', 'dcast-video-hosting-live-streaming-paywall' ), 'secondary', '', false );
			echo '</form>';
		}

		$result = 'videos' === $tab ? $client->list_videos( $paged, 20, $search ) : $client->list_streams( $paged, 20 );
		if ( ! $result['ok'] ) {
			echo '<div class="notice notice-error">' . wp_kses_post( DCAST_Live_Embed::error_html( $result['error'] ) ) . '</div></div>';
			return;
		}

		$kind = 'videos' === $tab ? 'video' : 'stream';
		$rows = (array) ( 'video' === $kind ? ( $result['data']['videos'] ?? array() ) : ( $result['data']['streams'] ?? array() ) );
		self::render_table( $kind, $rows );

		$pages = max( 1, (int) ( $result['data']['pagination']['pages'] ?? 1 ) );
		if ( $pages > 1 ) {
			$args = array( 'tab' => $tab, 's' => $search );
			echo '<p class="tablenav-pages">';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( add_query_arg( $args + array( 'paged' => $paged - 1 ), $base ) ) . '">&laquo; ' . esc_html__( 'Previous', 'dcast-video-hosting-live-streaming-paywall' ) . '</a> ';
			}
			/* translators: 1: current page, 2: number of pages. */
			echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'dcast-video-hosting-live-streaming-paywall' ), $paged, $pages ) );
			if ( $paged < $pages ) {
				echo ' <a class="button" href="' . esc_url( add_query_arg( $args + array( 'paged' => $paged + 1 ), $base ) ) . '">' . esc_html__( 'Next', 'dcast-video-hosting-live-streaming-paywall' ) . ' &raquo;</a>';
			}
			echo '</p>';
		}
		echo '</div>';
	}

	private static function render_create_form(): void {
		echo '<div class="card" style="max-width:none;margin-bottom:16px;"><h2>' . esc_html__( 'Create a stream', 'dcast-video-hosting-live-streaming-paywall' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dcast_live_create_stream' );
		echo '<input type="hidden" name="action" value="dcast_live_create_stream">';
		echo '<input type="hidden" name="idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		echo '<p><label>' . esc_html__( 'Title', 'dcast-video-hosting-live-streaming-paywall' ) . '<br><input type="text" name="title" class="regular-text" required maxlength="200"></label></p>';
		echo '<p><label>' . esc_html__( 'Who can watch', 'dcast-video-hosting-live-streaming-paywall' ) . '<br><select name="visibility">';
		echo '<option value="PUBLIC">' . esc_html__( 'Everyone (also listed on your DCAST channel)', 'dcast-video-hosting-live-streaming-paywall' ) . '</option>';
		echo '<option value="LINK_ONLY">' . esc_html__( 'Only where it is embedded or linked', 'dcast-video-hosting-live-streaming-paywall' ) . '</option>';
		echo '</select></label></p>';
		echo '<p><label><input type="checkbox" name="new_post" value="1" checked> ' . esc_html__( 'Also create a draft post with this stream', 'dcast-video-hosting-live-streaming-paywall' ) . '</label></p>';
		submit_button( __( 'Create stream', 'dcast-video-hosting-live-streaming-paywall' ), 'primary', 'submit', false );
		echo '</form></div>';
	}

	private static function render_table( string $kind, array $rows ): void {
		if ( ! $rows ) {
			echo '<p>' . esc_html( 'video' === $kind ? __( 'No videos in this DCAST account yet.', 'dcast-video-hosting-live-streaming-paywall' ) : __( 'No streams in this DCAST account yet.', 'dcast-video-hosting-live-streaming-paywall' ) ) . '</p>';
			return;
		}
		$targets = self::recent_targets();

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Title', 'dcast-video-hosting-live-streaming-paywall' ) . '</th><th>' . esc_html__( 'Status', 'dcast-video-hosting-live-streaming-paywall' ) . '</th><th>' . esc_html__( 'Created', 'dcast-video-hosting-live-streaming-paywall' ) . '</th><th>' . esc_html__( 'Put on this site', 'dcast-video-hosting-live-streaming-paywall' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || ! DCAST_Live_Api_Client::is_valid_id( (string) $row['id'] ) ) {
				continue;
			}
			$id      = (string) $row['id'];
			$created = ! empty( $row['createdAt'] ) ? strtotime( (string) $row['createdAt'] ) : false;
			echo '<tr><td><strong>' . esc_html( (string) ( $row['title'] ?? $id ) ) . '</strong>';
			if ( 'stream' === $kind && current_user_can( 'manage_options' ) ) {
				self::render_encoder_details( $row );
			}
			echo '</td><td>' . esc_html( (string) ( $row['status'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( $created ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created ) : '' ) . '</td><td>';

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">';
			wp_nonce_field( 'dcast_live_insert_' . $kind . '_' . $id );
			echo '<input type="hidden" name="action" value="dcast_live_insert"><input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="item_id" value="' . esc_attr( $id ) . '">';
			echo '<button type="submit" name="target" value="new" class="button button-primary">' . esc_html__( 'New post', 'dcast-video-hosting-live-streaming-paywall' ) . '</button>';
			if ( $targets ) {
				echo '<select name="post_id" aria-label="' . esc_attr__( 'Existing post or page', 'dcast-video-hosting-live-streaming-paywall' ) . '">';
				foreach ( $targets as $p ) {
					echo '<option value="' . esc_attr( (string) $p->ID ) . '">' . esc_html( ( '' !== $p->post_title ? $p->post_title : __( '(no title)', 'dcast-video-hosting-live-streaming-paywall' ) ) . ' (' . $p->post_type . ', ' . $p->post_status . ')' ) . '</option>';
				}
				echo '</select><button type="submit" name="target" value="existing" class="button">' . esc_html__( 'Add to the end', 'dcast-video-hosting-live-streaming-paywall' ) . '</button>';
			}
			echo '</form>';
			echo '<p class="description">' . esc_html__( 'In the editor: add the "DCAST player" block. Classic editor:', 'dcast-video-hosting-live-streaming-paywall' ) . ' <code>' . esc_html( DCAST_Live_Embed::shortcode_text( $kind, $id ) ) . '</code></p>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Server address and stream key for the encoder (OBS), hidden until asked for. Administrators only. */
	private static function render_encoder_details( array $row ): void {
		$rtmp = (string) ( $row['ingest']['rtmp'] ?? '' );
		$key  = (string) ( $row['streamKey'] ?? '' );
		if ( '' === $rtmp && '' === $key ) {
			return;
		}
		$server = ( '' !== $key && str_ends_with( $rtmp, '/' . $key ) ) ? substr( $rtmp, 0, -strlen( '/' . $key ) ) : $rtmp;
		echo '<details style="margin-top:6px;"><summary>' . esc_html__( 'Encoder settings (OBS)', 'dcast-video-hosting-live-streaming-paywall' ) . '</summary>';
		if ( '' !== $server ) {
			echo '<p>' . esc_html__( 'Server', 'dcast-video-hosting-live-streaming-paywall' ) . '<br><input type="text" readonly class="regular-text code" value="' . esc_attr( $server ) . '" onfocus="this.select()"></p>';
		}
		if ( '' !== $key ) {
			echo '<p>' . esc_html__( 'Stream key (keep it secret)', 'dcast-video-hosting-live-streaming-paywall' ) . '<br><input type="password" readonly class="regular-text code" value="' . esc_attr( $key ) . '" onfocus="this.type=\'text\';this.select()" onblur="this.type=\'password\'"></p>';
		}
		echo '</details>';
	}

	/** Recent posts and pages the current user may edit: the "add to the end" targets. */
	private static function recent_targets(): array {
		$posts = get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => array( 'draft', 'publish', 'pending', 'future', 'private' ),
				'posts_per_page' => 20,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		return array_values( array_filter( $posts, static fn( $p ) => current_user_can( 'edit_post', $p->ID ) ) );
	}

	/* ------------------------------------------------------------------ upload screen */

	/**
	 * The file goes from the browser straight to DCAST: this site asks DCAST for a signed
	 * address for one video (the API key stays on the server) and the browser sends the bytes
	 * there in pieces. Nothing passes through this site's own upload limits or disk.
	 */
	public static function render_upload(): void {
		if ( ! DCAST_Live_Rest::can_upload() ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Upload to DCAST', 'dcast-video-hosting-live-streaming-paywall' ) . '</h1>';
		if ( ! DCAST_Live_Api_Client::from_settings()->has_key() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Connect your DCAST account first: save your API key on the settings page.', 'dcast-video-hosting-live-streaming-paywall' ) . '</p></div></div>';
			return;
		}
		echo '<p>' . esc_html__( 'The video goes from this computer straight to your DCAST account, so the upload size limit of this site does not apply. When DCAST has prepared it, the video is in the DCAST player block and in the list of videos.', 'dcast-video-hosting-live-streaming-paywall' ) . '</p>';
		echo '<noscript><div class="notice notice-error"><p>' . esc_html__( 'Uploading needs JavaScript in this browser.', 'dcast-video-hosting-live-streaming-paywall' ) . '</p></div></noscript>';

		echo '<form id="dcast-live-upload-form" class="card" style="max-width:none;">';
		echo '<p><label for="dcast-live-file">' . esc_html__( 'Video file', 'dcast-video-hosting-live-streaming-paywall' ) . '</label><br><input type="file" id="dcast-live-file" accept="video/*,.mp4,.mov,.mkv,.webm,.avi,.m4v" required></p>';
		echo '<p><label for="dcast-live-title">' . esc_html__( 'Title', 'dcast-video-hosting-live-streaming-paywall' ) . '</label><br><input type="text" id="dcast-live-title" class="regular-text" maxlength="200" placeholder="' . esc_attr__( 'The file name if left empty', 'dcast-video-hosting-live-streaming-paywall' ) . '"></p>';
		echo '<p><label for="dcast-live-visibility">' . esc_html__( 'Who can watch', 'dcast-video-hosting-live-streaming-paywall' ) . '</label><br><select id="dcast-live-visibility">';
		echo '<option value="PUBLIC">' . esc_html__( 'Everyone (also listed on your DCAST channel)', 'dcast-video-hosting-live-streaming-paywall' ) . '</option>';
		echo '<option value="LINK_ONLY">' . esc_html__( 'Only where it is embedded or linked', 'dcast-video-hosting-live-streaming-paywall' ) . '</option>';
		echo '</select></p>';
		echo '<p><button type="submit" class="button button-primary" id="dcast-live-upload-start">' . esc_html__( 'Upload to DCAST', 'dcast-video-hosting-live-streaming-paywall' ) . '</button> ';
		echo '<button type="button" class="button" id="dcast-live-upload-cancel" hidden>' . esc_html__( 'Cancel upload', 'dcast-video-hosting-live-streaming-paywall' ) . '</button></p>';
		echo '<div id="dcast-live-upload-progress" hidden><progress max="100" value="0" style="width:100%;max-width:640px;height:18px;"></progress><p class="dcast-live-upload-text" aria-live="polite"></p></div>';
		echo '<div id="dcast-live-upload-result" aria-live="polite"></div>';
		echo '</form></div>';
	}

	/* ------------------------------------------------------------------ actions */

	public static function handle_create_stream(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dcast-video-hosting-live-streaming-paywall' ), 403 );
		}
		check_admin_referer( 'dcast_live_create_stream' );

		$title      = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$visibility = isset( $_POST['visibility'] ) ? sanitize_key( wp_unslash( $_POST['visibility'] ) ) : '';
		$visibility = strtoupper( $visibility );
		$idem       = isset( $_POST['idempotency_key'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ) ) ) : '';
		$new_post   = ! empty( $_POST['new_post'] );

		if ( ! in_array( $visibility, self::VISIBILITIES, true ) ) {
			$visibility = 'PUBLIC';
		}
		if ( strlen( (string) $idem ) < 8 ) {
			$idem = wp_generate_uuid4();
		}

		$result = DCAST_Live_Api_Client::from_settings()->create_stream( $title, $visibility, (string) $idem );
		if ( ! $result['ok'] ) {
			self::flash( array( 'error' => $result['error'] ) );
			self::back();
		}

		$s       = (array) $result['data'];
		$id      = (string) ( $s['id'] ?? '' );
		$post_id = 0;
		if ( $new_post && DCAST_Live_Api_Client::is_valid_id( $id ) ) {
			$post_id = self::create_draft( 'stream', $id, (string) ( $s['title'] ?? $title ) );
		}
		self::flash(
			array(
				'created' => array(
					'id'     => $id,
					'title'  => (string) ( $s['title'] ?? $title ),
					'postId' => $post_id,
				),
			)
		);
		self::back();
	}

	public static function handle_insert(): void {
		$kind = isset( $_POST['kind'] ) && 'video' === $_POST['kind'] ? 'video' : 'stream';
		$id   = isset( $_POST['item_id'] ) ? sanitize_text_field( wp_unslash( $_POST['item_id'] ) ) : '';
		if ( ! current_user_can( 'edit_posts' ) || ! DCAST_Live_Api_Client::is_valid_id( $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dcast-video-hosting-live-streaming-paywall' ), 403 );
		}
		check_admin_referer( 'dcast_live_insert_' . $kind . '_' . $id );

		$target = isset( $_POST['target'] ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : 'new';
		$title  = '';

		if ( 'existing' === $target ) {
			$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
			$post    = $post_id ? get_post( $post_id ) : null;
			if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
				wp_die( esc_html__( 'You are not allowed to edit this post.', 'dcast-video-hosting-live-streaming-paywall' ), 403 );
			}
			$updated = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => rtrim( $post->post_content ) . "\n\n" . self::content_for( $kind, $id, $post_id ),
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				wp_die( esc_html( $updated->get_error_message() ) );
			}
			wp_safe_redirect( (string) get_edit_post_link( $post_id, 'raw' ) );
			exit;
		}

		// A title for the new draft comes from the item itself (one read; an error leaves it empty).
		$client = DCAST_Live_Api_Client::from_settings();
		$item   = $client->request( 'GET', ( 'video' === $kind ? '/videos/' : '/streams/' ) . rawurlencode( $id ) );
		if ( $item['ok'] && is_array( $item['data'] ) ) {
			$title = (string) ( $item['data']['title'] ?? '' );
		}
		$post_id = self::create_draft( $kind, $id, $title );
		if ( ! $post_id ) {
			wp_die( esc_html__( 'The draft could not be created.', 'dcast-video-hosting-live-streaming-paywall' ) );
		}
		wp_safe_redirect( (string) get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	public static function handle_allow_site(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dcast-video-hosting-live-streaming-paywall' ), 403 );
		}
		check_admin_referer( 'dcast_live_allow_site' );

		$client = DCAST_Live_Api_Client::from_settings();
		$me     = $client->me();
		if ( ! $me['ok'] ) {
			self::flash( array( 'error' => $me['error'] ) );
			self::back( DCAST_Live_Settings::PAGE );
		}
		$list = array_values( array_filter( (array) ( $me['data']['embedAllowlist'] ?? array() ), 'is_string' ) );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		// An empty list already allows every site; adding one entry would narrow it to this site only.
		if ( '' !== $host && $list && ! DCAST_Live_Settings::host_allowed( $host, $list ) ) {
			$list[] = $host;
			$saved  = $client->set_embed_allowlist( $list );
			if ( ! $saved['ok'] ) {
				self::flash( array( 'error' => $saved['error'] ) );
				self::back( DCAST_Live_Settings::PAGE );
			}
		}
		/* translators: %s: this site's host name. */
		self::flash( array( 'success' => sprintf( __( '%s may now show your DCAST player.', 'dcast-video-hosting-live-streaming-paywall' ), $host ) ) );
		self::back( DCAST_Live_Settings::PAGE );
	}

	/** Block markup when the post uses the block editor, the shortcode otherwise. */
	private static function content_for( string $kind, string $id, int $post_id = 0 ): string {
		$blocks = function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( $post_id ? (string) get_post_type( $post_id ) : 'post' );
		return $blocks ? DCAST_Live_Embed::block_markup( $kind, $id ) : DCAST_Live_Embed::shortcode_text( $kind, $id );
	}

	private static function create_draft( string $kind, string $id, string $title ): int {
		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => self::content_for( $kind, $id ),
			),
			true
		);
		return is_wp_error( $post_id ) ? 0 : (int) $post_id;
	}

	/* ------------------------------------------------------------------ settings screen */

	public static function render_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$has_key = '' !== DCAST_Live_Settings::api_key();
		$links   = DCAST_Live_Settings::help_links();

		echo '<div class="wrap"><h1>' . esc_html__( 'DCAST settings', 'dcast-video-hosting-live-streaming-paywall' ) . '</h1>';
		self::render_flash();
		settings_errors();

		echo '<form method="post" action="options.php">';
		settings_fields( DCAST_Live_Settings::GROUP );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="dcast_live_api_key">' . esc_html__( 'API key', 'dcast-video-hosting-live-streaming-paywall' ) . '</label></th><td>';
		echo '<input type="password" id="dcast_live_api_key" name="' . esc_attr( DCAST_Live_Settings::OPT_KEY ) . '" value="" class="regular-text code" autocomplete="off" placeholder="' . esc_attr( $has_key ? __( 'A key is saved. Leave empty to keep it.', 'dcast-video-hosting-live-streaming-paywall' ) : 'pk_...' ) . '">';
		echo '<p class="description">' . wp_kses(
			sprintf(
				/* translators: %s: URL of the API keys page in the DCAST account. */
				__( 'Create a key in your DCAST account: <a href="%s" target="_blank" rel="noopener">Settings, API Keys</a>. To create streams and upload videos from this site the key needs STANDARD or FULL_ACCESS access; READ_ONLY is enough for showing players. The key is stored on this site and is never shown again.', 'dcast-video-hosting-live-streaming-paywall' ),
				esc_url( $links['keys'] )
			),
			array(
				'a' => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
			)
		) . '</p>';
		if ( $has_key ) {
			echo '<p><label><input type="checkbox" name="dcast_live_forget_key" value="1"> ' . esc_html__( 'Remove the saved key', 'dcast-video-hosting-live-streaming-paywall' ) . '</label></p>';
		}
		echo '</td></tr>';

		$base_locked    = defined( 'DCAST_LIVE_API_BASE' );
		$cabinet_locked = defined( 'DCAST_LIVE_CABINET_URL' );
		echo '<tr><th scope="row"><label for="dcast_live_api_base">' . esc_html__( 'API address', 'dcast-video-hosting-live-streaming-paywall' ) . '</label></th><td>';
		echo '<input type="url" id="dcast_live_api_base" name="' . esc_attr( DCAST_Live_Settings::OPT_BASE ) . '" value="' . esc_attr( DCAST_Live_Settings::api_base() ) . '" class="regular-text code"' . ( $base_locked ? ' readonly' : '' ) . '>';
		/* translators: %s: default API address. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Default: %s', 'dcast-video-hosting-live-streaming-paywall' ), DCAST_Live_Settings::DEFAULT_BASE ) ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="dcast_live_cabinet_url">' . esc_html__( 'DCAST account address', 'dcast-video-hosting-live-streaming-paywall' ) . '</label></th><td>';
		echo '<input type="url" id="dcast_live_cabinet_url" name="' . esc_attr( DCAST_Live_Settings::OPT_CABINET ) . '" value="' . esc_attr( DCAST_Live_Settings::cabinet_url() ) . '" class="regular-text code"' . ( $cabinet_locked ? ' readonly' : '' ) . '>';
		/* translators: %s: default account address. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Used for help links. Default: %s', 'dcast-video-hosting-live-streaming-paywall' ), DCAST_Live_Settings::DEFAULT_CABINET ) ) . '</p></td></tr>';

		echo '</tbody></table>';
		submit_button();
		echo '</form>';

		if ( $has_key ) {
			self::render_connection();
		}
		echo '</div>';
	}

	private static function render_connection(): void {
		echo '<h2>' . esc_html__( 'Connection', 'dcast-video-hosting-live-streaming-paywall' ) . '</h2>';
		$me = DCAST_Live_Api_Client::from_settings()->me();
		if ( ! $me['ok'] ) {
			echo '<div class="notice notice-error inline">' . wp_kses_post( DCAST_Live_Embed::error_html( $me['error'] ) ) . '</div>';
			return;
		}
		$d       = (array) $me['data'];
		$account = (string) ( $d['user']['email'] ?? $d['user']['username'] ?? '' );
		/* translators: 1: account email or username, 2: plan name. */
		echo '<p>' . esc_html( sprintf( __( 'Connected to %1$s (plan: %2$s).', 'dcast-video-hosting-live-streaming-paywall' ), $account, (string) ( $d['plan'] ?? '' ) ) ) . '</p>';

		$list = array_values( array_filter( (array) ( $d['embedAllowlist'] ?? array() ), 'is_string' ) );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $list ) {
			echo '<p>' . esc_html__( 'Your DCAST account lets every website show your player, so this site can too.', 'dcast-video-hosting-live-streaming-paywall' ) . '</p>';
		} elseif ( DCAST_Live_Settings::host_allowed( $host, $list ) ) {
			/* translators: %s: this site's host name. */
			echo '<p>' . esc_html( sprintf( __( 'Your DCAST account allows %s to show your player.', 'dcast-video-hosting-live-streaming-paywall' ), $host ) ) . '</p>';
		} else {
			echo '<div class="notice notice-warning inline"><p>';
			/* translators: %s: this site's host name. */
			echo esc_html( sprintf( __( 'Your DCAST account limits which websites may show your player, and %s is not on the list: visitors here will see an empty frame.', 'dcast-video-hosting-live-streaming-paywall' ), $host ) );
			echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'dcast_live_allow_site' );
			echo '<input type="hidden" name="action" value="dcast_live_allow_site">';
			/* translators: %s: this site's host name. */
			submit_button( sprintf( __( 'Allow %s', 'dcast-video-hosting-live-streaming-paywall' ), $host ), 'primary', 'submit', false );
			echo '</form></div>';
		}
	}

	/* ------------------------------------------------------------------ flash messages */

	private static function flash( array $message ): void {
		set_transient( 'dcast_live_flash_' . get_current_user_id(), $message, 10 * MINUTE_IN_SECONDS );
	}

	private static function render_flash(): void {
		$key = 'dcast_live_flash_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( ! is_array( $msg ) ) {
			return;
		}
		delete_transient( $key );

		if ( ! empty( $msg['error'] ) ) {
			echo '<div class="notice notice-error is-dismissible">' . wp_kses_post( DCAST_Live_Embed::error_html( (array) $msg['error'] ) ) . '</div>';
		}
		if ( ! empty( $msg['success'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( (string) $msg['success'] ) . '</p></div>';
		}
		if ( ! empty( $msg['created'] ) ) {
			$c = (array) $msg['created'];
			echo '<div class="notice notice-success"><p><strong>';
			/* translators: %s: stream title. */
			echo esc_html( sprintf( __( 'Stream "%s" is created.', 'dcast-video-hosting-live-streaming-paywall' ), (string) $c['title'] ) );
			echo '</strong> ' . esc_html__( 'Point your encoder (OBS) at the server below with this stream key.', 'dcast-video-hosting-live-streaming-paywall' ) . '</p>';
			// The key is read again from DCAST here rather than kept in the flash, so it is never stored on this site.
			$id = (string) ( $c['id'] ?? '' );
			if ( DCAST_Live_Api_Client::is_valid_id( $id ) && current_user_can( 'manage_options' ) ) {
				$stream = DCAST_Live_Api_Client::from_settings()->request( 'GET', '/streams/' . rawurlencode( $id ) );
				if ( $stream['ok'] && is_array( $stream['data'] ) ) {
					self::render_encoder_details( $stream['data'] );
				}
			}
			if ( ! empty( $c['postId'] ) ) {
				echo '<p><a class="button button-primary" href="' . esc_url( (string) get_edit_post_link( (int) $c['postId'] ) ) . '">' . esc_html__( 'Open the draft post with this stream', 'dcast-video-hosting-live-streaming-paywall' ) . '</a></p>';
			}
			echo '</div>';
		}
	}

	private static function back( string $page = self::PAGE_MAIN ): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}
}
