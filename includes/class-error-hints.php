<?php
/**
 * What the site owner should do about a DCAST Partner API error.
 *
 * The API answers { success:false, error:{ code, message, field? } }. When the answer
 * itself carries howToFix, that text is shown as is; otherwise the advice comes from
 * this table, keyed by the same codes the public limits page lists. Numbers and plan
 * names are never written here: they come from the API's own message.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DCAST_Live_Error_Hints {

	/**
	 * @param string $code    API error code (NOT_FOUND, PLAN_LIMIT, ...).
	 * @param int    $status  HTTP status, 0 when no answer came back.
	 * @param string $message API message.
	 * @param array  $links   ['keys' => url, 'pricing' => url, 'settings' => url].
	 * @param string $field   Field the API named, if any.
	 */
	public static function hint_for( string $code, int $status, string $message, array $links = array(), string $field = '' ): string {
		$keys     = $links['keys'] ?? '';
		$pricing  = $links['pricing'] ?? '';
		$settings = $links['settings'] ?? '';

		$reconnect = sprintf(
			/* translators: 1: DCAST API keys page URL, 2: plugin settings page URL. */
			__( 'Create an API key in your DCAST account (Settings, API Keys: %1$s) and save it on the DCAST settings page of this site (%2$s). The key starts with pk_.', 'dcast-video-hosting-live-streaming-paywall' ),
			$keys,
			$settings
		);
		$plan = sprintf(
			/* translators: %s: DCAST pricing page URL. */
			__( 'Your DCAST plan does not allow this; the message above names the limit. The plans page shows which plan includes it: %s', 'dcast-video-hosting-live-streaming-paywall' ),
			$pricing
		);

		switch ( $code ) {
			case 'UNAUTHORIZED':
			case 'INVALID_KEY':
			case 'INVALID_KEY_FORMAT':
			case 'KEY_DISABLED':
			case 'KEY_EXPIRED':
			case 'NO_KEY':
				return $reconnect;
			case 'INSUFFICIENT_SCOPE':
			case 'PERMISSION_DENIED':
				return sprintf(
					/* translators: 1: DCAST API keys page URL, 2: plugin settings page URL. */
					__( 'This API key\'s access level does not allow this action. Create a key with STANDARD or FULL_ACCESS access in DCAST (%1$s) and save it on the DCAST settings page of this site (%2$s).', 'dcast-video-hosting-live-streaming-paywall' ),
					$keys,
					$settings
				);
			case 'VERIFICATION_REQUIRED':
				return __( 'Your DCAST account email is not confirmed yet, and the one free first item of this kind is already used. Open the confirmation letter from DCAST, then try again.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'EMAIL_NOT_VERIFIED':
				return __( 'Your DCAST account email is not confirmed yet. Open the confirmation letter from DCAST, then try again.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'NOT_FOUND':
				if ( preg_match( '/^endpoint not found/i', trim( $message ) ) ) {
					return sprintf(
						/* translators: %s: plugin settings page URL. */
						__( 'The DCAST API at the address on the settings page does not offer this operation. Check the address (%s); if it is the default one, DCAST has not enabled this operation yet, so try again later or write to DCAST support.', 'dcast-video-hosting-live-streaming-paywall' ),
						$settings
					);
				}
				if ( '' === trim( $message ) || preg_match( '/^(?!(file|thumbnail|recording|preview|endpoint)\b)[\w -]*\bnot found\b/i', trim( $message ) ) ) {
					return __( 'This stream or video is not in the connected DCAST account (or it was deleted). Pick one from the DCAST list on this site.', 'dcast-video-hosting-live-streaming-paywall' );
				}
				return __( 'The item exists, but what was asked for is not there in its current state. Check its status in the DCAST list on this site.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'BAD_REQUEST':
			case 'UNSUPPORTED_FIELD':
			case 'INVALID_VISIBILITY':
				return '' !== $field
					/* translators: %s: name of the field DCAST rejected. */
					? sprintf( __( 'The value of "%s" was not accepted. Correct it and try again.', 'dcast-video-hosting-live-streaming-paywall' ), $field )
					: __( 'One of the values was not accepted. Correct it and try again.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'PLAN_LIMIT':
			case 'PLAN_LIMIT_EXCEEDED':
			case 'QUOTA_EXCEEDED':
				return $plan;
			case 'DAILY_QUOTA_EXCEEDED':
				return __( 'The daily request quota of this API key is used up. It resets at 00:00 UTC.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'RATE_LIMITED':
			case 'RATE_LIMIT':
				return __( 'Too many requests in a short time. Wait a minute and try again.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'IDEMPOTENCY_IN_FLIGHT':
				return __( 'The first request is still running. Reload the stream list in a few seconds instead of creating the stream again.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'IDEMPOTENCY_KEY_REUSE':
				return __( 'This form was already sent with different values. Reload the page and send it again.', 'dcast-video-hosting-live-streaming-paywall' );
			case 'API_UNREACHABLE':
				return sprintf(
					/* translators: %s: plugin settings page URL. */
					__( 'DCAST did not answer. Try again in a few seconds; if it repeats, check the API address on the DCAST settings page (%s).', 'dcast-video-hosting-live-streaming-paywall' ),
					$settings
				);
			case 'BAD_RESPONSE':
				return sprintf(
					/* translators: %s: plugin settings page URL. */
					__( 'The API address on the DCAST settings page answered, but not like the DCAST Partner API. Check the address (%s).', 'dcast-video-hosting-live-streaming-paywall' ),
					$settings
				);
			case 'SERVICE_UNAVAILABLE':
				return __( 'DCAST has no free capacity right now. Try again in a few seconds.', 'dcast-video-hosting-live-streaming-paywall' );
		}

		if ( 401 === $status ) {
			return $reconnect;
		}
		if ( 429 === $status ) {
			return __( 'Too many requests in a short time. Wait a minute and try again.', 'dcast-video-hosting-live-streaming-paywall' );
		}
		if ( 403 === $status && preg_match( '/plan|upgrade|limit/i', $code . ' ' . $message ) ) {
			return $plan;
		}
		if ( $status >= 500 ) {
			return __( 'DCAST had an internal error. Try again; if it repeats, write to DCAST support and quote the request id below.', 'dcast-video-hosting-live-streaming-paywall' );
		}
		return '';
	}
}
