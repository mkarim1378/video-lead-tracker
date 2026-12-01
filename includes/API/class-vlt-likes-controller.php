<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles public likes (for guests and logged-in users), popular sorting,
 * logged-in saved videos sync (user_meta), and Voorodak/WooCommerce login return redirects.
 */
class VLT_Likes_Controller {

	const NAMESPACE = 'karno/v1';

	/**
	 * Register all hooks for REST fields/routes, auth bridge, and login redirects.
	 */
	public static function init() {
		add_action( 'rest_api_init', [ self::class, 'register_rest' ] );
		add_filter( 'rest_post_query', [ self::class, 'filter_popular_rest_query' ], 10, 2 );
		add_filter( 'rest_vlt_video_query', [ self::class, 'filter_popular_rest_query' ], 10, 2 );

		add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue_auth_bridge' ] );
		add_action( 'wp_ajax_karno_toggle_saved_video', [ self::class, 'ajax_toggle_saved_video' ] );

		add_filter( 'woocommerce_login_redirect', [ self::class, 'filter_woocommerce_login_redirect' ], 99 );
		add_action( 'wp_footer', [ self::class, 'render_voorodak_backurl_bridge' ], 999 );
	}

	/**
	 * Register the `karno_likes` REST field and public `/karno/v1/like` toggle endpoint.
	 */
	public static function register_rest() {
		register_rest_field(
			[ 'post', 'vlt_video' ],
			'karno_likes',
			[
				'get_callback' => function ( $object ) {
					return max( 0, (int) get_post_meta( (int) $object['id'], '_karno_likes_count', true ) );
				},
				'schema'       => [
					'description' => 'Total public like count',
					'type'        => 'integer',
					'context'     => [ 'view', 'edit' ],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/like',
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ self::class, 'handle_toggle_like' ],
			]
		);
	}

	/**
	 * Toggle like/unlike for guests and logged-in users with per-visitor deduplication.
	 */
	public static function handle_toggle_like( WP_REST_Request $request ) {
		$post_id      = absint( $request->get_param( 'post_id' ) );
		$liked        = (bool) $request->get_param( 'liked' );
		$client_token = sanitize_text_field( (string) $request->get_param( 'client_token' ) );

		if ( ! $post_id || 'publish' !== get_post_status( $post_id ) ) {
			return new WP_Error( 'invalid_post', 'محتوا یافت نشد.', [ 'status' => 404 ] );
		}

		$post_type = get_post_type( $post_id );
		if ( ! in_array( $post_type, [ 'post', 'vlt_video' ], true ) ) {
			return new WP_Error( 'invalid_type', 'نوع محتوا پشتیبانی نمی‌شود.', [ 'status' => 400 ] );
		}

		$user_id = get_current_user_id();
		if ( $user_id ) {
			$voter_key = 'u_' . $user_id;
		} else {
			$ip        = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			$seed      = $client_token ? $client_token : $ip;
			$voter_key = 'g_' . substr( hash( 'sha256', wp_salt( 'auth' ) . '|' . $seed ), 0, 20 );
		}

		$voters    = get_post_meta( $post_id, '_karno_liker_hashes', true );
		$voters    = is_array( $voters ) ? $voters : [];
		$count     = max( 0, (int) get_post_meta( $post_id, '_karno_likes_count', true ) );
		$has_voted = in_array( $voter_key, $voters, true );

		if ( $liked && ! $has_voted ) {
			$voters[] = $voter_key;
			$count++;
			update_post_meta( $post_id, '_karno_liker_hashes', $voters );
			update_post_meta( $post_id, '_karno_likes_count', $count );
		} elseif ( ! $liked && $has_voted ) {
			$voters = array_values( array_diff( $voters, [ $voter_key ] ) );
			$count  = max( 0, $count - 1 );
			update_post_meta( $post_id, '_karno_liker_hashes', $voters );
			update_post_meta( $post_id, '_karno_likes_count', $count );
		}

		$response = rest_ensure_response(
			[
				'success'    => true,
				'postId'     => $post_id,
				'likesCount' => $count,
				'liked'      => $liked,
			]
		);
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $response;
	}

	/**
	 * Sort REST queries by most likes when `karno_sort=popular` is passed,
	 * preserving posts with zero likes (no meta key yet).
	 */
	public static function filter_popular_rest_query( $args, $request ) {
		if ( 'popular' !== $request->get_param( 'karno_sort' ) ) {
			return $args;
		}

		$likes_meta = [
			'relation'              => 'OR',
			'karno_likes_clause'    => [
				'key'     => '_karno_likes_count',
				'type'    => 'NUMERIC',
				'compare' => 'EXISTS',
			],
			'karno_no_likes_clause' => [
				'key'     => '_karno_likes_count',
				'compare' => 'NOT EXISTS',
			],
		];

		if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
			$args['meta_query'] = [
				'relation' => 'AND',
				$args['meta_query'],
				$likes_meta,
			];
		} else {
			$args['meta_query'] = $likes_meta;
		}

		$args['orderby'] = [
			'karno_likes_clause' => 'DESC',
			'date'               => 'DESC',
		];

		return $args;
	}

	/**
	 * Expose login state and saved video IDs to the front-end Elementor widget.
	 */
	public static function enqueue_auth_bridge() {
		$is_logged_in = is_user_logged_in();
		$saved_ids    = [];

		if ( $is_logged_in ) {
			$raw = get_user_meta( get_current_user_id(), '_karno_saved_videos', true );
			if ( is_array( $raw ) ) {
				$saved_ids = array_values( array_filter( array_map( 'absint', $raw ) ) );
			}
		}

		wp_register_script( 'karno-video-auth-bridge', false, [], VLT_VERSION, false );
		wp_enqueue_script( 'karno-video-auth-bridge' );
		wp_add_inline_script(
			'karno-video-auth-bridge',
			'window.karnoVideoAuth = ' . wp_json_encode(
				[
					'isLoggedIn' => $is_logged_in,
					'savedIds'   => $saved_ids,
					'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
					'nonce'      => $is_logged_in ? wp_create_nonce( 'karno_saved_videos_nonce' ) : '',
				]
			) . ';'
		);
	}

	/**
	 * Persist/remove a saved `vlt_video` ID inside the logged-in user's meta.
	 */
	public static function ajax_toggle_saved_video() {
		check_ajax_referer( 'karno_saved_videos_nonce', 'nonce' );

		$user_id  = get_current_user_id();
		$video_id = isset( $_POST['video_id'] ) ? absint( $_POST['video_id'] ) : 0;
		$save     = isset( $_POST['save'] ) && '1' === $_POST['save'];

		if ( ! $user_id || ! $video_id || 'vlt_video' !== get_post_type( $video_id ) ) {
			wp_send_json_error( [ 'message' => 'درخواست نامعتبر است.' ], 400 );
		}

		$saved = get_user_meta( $user_id, '_karno_saved_videos', true );
		$saved = is_array( $saved ) ? array_values( array_filter( array_map( 'absint', $saved ) ) ) : [];

		if ( $save && ! in_array( $video_id, $saved, true ) ) {
			$saved[] = $video_id;
		} elseif ( ! $save ) {
			$saved = array_values( array_diff( $saved, [ $video_id ] ) );
		}

		update_user_meta( $user_id, '_karno_saved_videos', $saved );
		wp_send_json_success( [ 'savedIds' => $saved ] );
	}

	/**
	 * Respect `?redirect_to=` on standard WooCommerce login.
	 */
	public static function filter_woocommerce_login_redirect( $redirect ) {
		if ( ! empty( $_REQUEST['redirect_to'] ) ) {
			$candidate = esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) );
			return wp_validate_redirect( $candidate, $redirect );
		}
		return $redirect;
	}

	/**
	 * Override `voorodak_data.backurl` before Voorodak's DOMContentLoaded handler runs
	 * so OTP/password login returns users to the originating same-origin page.
	 */
	public static function render_voorodak_backurl_bridge() {
		if ( is_user_logged_in() ) {
			return;
		}
		?>
		<script>
		(function () {
			var params = new URLSearchParams(window.location.search);
			var redirectTo = params.get("redirect_to") || "";

			if (!redirectTo) {
				try {
					var raw = localStorage.getItem("ka_login_return_url");
					if (raw) {
						var parsedStore = JSON.parse(raw);
						if (parsedStore && parsedStore.url && parsedStore.expiresAt > Date.now()) {
							redirectTo = parsedStore.url;
						} else {
							localStorage.removeItem("ka_login_return_url");
						}
					}
				} catch (e) {}
			}

			if (!redirectTo) return;
			try {
				var parsedUrl = new URL(redirectTo, window.location.origin);
				if (parsedUrl.origin !== window.location.origin) return;
			} catch (e) {
				return;
			}

			if (window.voorodak_data && typeof window.voorodak_data === "object") {
				window.voorodak_data.backurl = redirectTo;
			}
		})();
		</script>
		<?php
	}
}
