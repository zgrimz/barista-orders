<?php
/**
 * Who can see and work the barista queue.
 *
 * The queue page is protected with WordPress's own page password
 * (Visibility → Password protected). Once the password is entered, the
 * rendered queue carries a token signed with the site's salts and the page's
 * current password; the queue's REST routes accept that token. Logged-in users
 * with the manage_barista_orders capability (administrators) are always
 * allowed. Changing the page password invalidates every old token.
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

class Barista_Access {

	const QUEUE_BLOCK = 'barista/queue';

	public static function user_can() {
		return current_user_can( Barista_Install::CAPABILITY );
	}

	/**
	 * Is this page set up as a barista page the current viewer may see?
	 *
	 * @param WP_Post $post The page.
	 * @return bool
	 */
	public static function can_view_page( $post ) {
		if ( self::user_can() ) {
			return true;
		}
		return $post instanceof WP_Post
			&& '' !== $post->post_password
			&& ! post_password_required( $post );
	}

	/**
	 * Token for the queue on a password-protected page, or '' if the page has
	 * no password (then only logged-in baristas can use the queue).
	 */
	public static function token_for( $post ) {
		if ( ! $post instanceof WP_Post || '' === $post->post_password ) {
			return '';
		}
		return $post->ID . '.' . self::sign( $post );
	}

	private static function sign( WP_Post $post ) {
		return hash_hmac( 'sha256', 'barista-queue|' . $post->ID . '|' . $post->post_password, wp_salt( 'auth' ) );
	}

	/**
	 * REST permission check for queue routes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_request( WP_REST_Request $request ) {
		if ( self::user_can() ) {
			return true;
		}
		$token = (string) $request->get_header( 'x_barista_token' );
		if ( preg_match( '/^(\d+)\.([a-f0-9]{64})$/', $token, $m ) ) {
			$post = get_post( (int) $m[1] );
			if (
				$post instanceof WP_Post
				&& 'publish' === $post->post_status
				&& '' !== $post->post_password
				&& has_block( self::QUEUE_BLOCK, $post )
				&& hash_equals( self::sign( $post ), $m[2] )
			) {
				return true;
			}
		}
		return new WP_Error( 'barista_forbidden', __( 'Please reload the barista page and enter its password.', 'barista-orders' ), array( 'status' => 401 ) );
	}
}
