<?php
/**
 * Plugin Name:       DCAST Video Hosting & Live Streaming with Paywall
 * Description:       Video hosting and live streaming with paywall by DCAST. Put your DCAST live streams and videos on this site with a block or a shortcode, upload videos to DCAST and create a stream from the WordPress admin. The embed code comes from your DCAST account; nothing is copied by hand.
 * Version:           0.2.7
 * Requires at least: 6.3
 * Requires PHP:      8.1
 * Author:            DCAST
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dcast-video-hosting-live-streaming-paywall
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DCAST_LIVE_VERSION', '0.2.7' );
define( 'DCAST_LIVE_FILE', __FILE__ );
define( 'DCAST_LIVE_DIR', __DIR__ );

require_once DCAST_LIVE_DIR . '/includes/class-error-hints.php';
require_once DCAST_LIVE_DIR . '/includes/class-api-client.php';
require_once DCAST_LIVE_DIR . '/includes/class-settings.php';
require_once DCAST_LIVE_DIR . '/includes/class-embed.php';
require_once DCAST_LIVE_DIR . '/includes/class-rest.php';
require_once DCAST_LIVE_DIR . '/includes/class-admin.php';

DCAST_Live_Settings::init();
DCAST_Live_Embed::init();
DCAST_Live_Rest::init();
DCAST_Live_Admin::init();
