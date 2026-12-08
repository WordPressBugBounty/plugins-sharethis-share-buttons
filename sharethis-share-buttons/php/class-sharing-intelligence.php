<?php
/**
 * Sharing Intelligence.
 *
 * @package ShareThisShareButtons
 */

namespace ShareThisShareButtons;

/**
 * Sharing Intelligence Class
 *
 * Adds a read-only analytics dashboard under the ShareThis menu. It mirrors the
 * Overview tab of Sharing Intelligence on platform.sharethis.com, using the same
 * platform-api endpoints, authenticated with the property secret.
 *
 * The data covers the last 30 days. It is fetched only when someone opens this
 * page, and at most once a day: no cron, and nothing runs on any other screen.
 *
 * @package ShareThisShareButtons
 */
class Sharing_Intelligence {

	/**
	 * Option holding the cached analytics. Not autoloaded.
	 *
	 * @var string
	 */
	const CACHE_OPTION = 'sharethis_sharing_intelligence';

	/**
	 * Option that stops two page views fetching at once.
	 *
	 * @var string
	 */
	const LOCK_OPTION = 'sharethis_sharing_intelligence_lock';

	/**
	 * Wait this long after platform-api fails to respond before trying again.
	 *
	 * @var int
	 */
	const RETRY_AFTER = HOUR_IN_SECONDS;

	/**
	 * Wait this long after a sign-in or verification error, unless the credentials change.
	 *
	 * @var int
	 */
	const AUTH_RETRY_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * Reporting window, in days.
	 *
	 * @var int
	 */
	const RANGE_DAYS = 30;

	/**
	 * Seconds to wait for the property lookup.
	 *
	 * @var int
	 */
	const PROPERTY_TIMEOUT = 10;

	/**
	 * Seconds to wait for the analytics queries, so a fetch stays under 30 seconds.
	 *
	 * @var int
	 */
	const QUERY_TIMEOUT = 15;

	/**
	 * Value of the fetch lock this request holds.
	 *
	 * @var string|null
	 */
	private $lock_token = null;

	/**
	 * Top shared pages kept in the cache.
	 *
	 * @var int
	 */
	const TOP_PAGES = 5;

	/**
	 * Menu slug of the dashboard.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'sharethis-sharing-intelligence';

	/**
	 * Parent menu slug, from Share_Buttons::define_sharethis_menus().
	 *
	 * @var string
	 */
	const PARENT_SLUG = 'sharethis-inline-sticky-share-buttons';

	/**
	 * Plugin instance.
	 *
	 * @var object
	 */
	public $plugin;

	/**
	 * Share Buttons instance, the source of the network colors.
	 *
	 * @var object
	 */
	public $share_buttons;

	/**
	 * Hook suffix of the dashboard page.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Class constructor.
	 *
	 * @param object $plugin        Plugin class.
	 * @param object $share_buttons Share Buttons class.
	 */
	public function __construct( $plugin, $share_buttons ) {
		$this->plugin        = $plugin;
		$this->share_buttons = $share_buttons;

		// The cache is not autoloaded, so Share_Buttons' cleanup does not see it.
		register_deactivation_hook(
			DIR_PATH . 'sharethis-share-buttons.php',
			array( __CLASS__, 'delete_cache' )
		);
	}

	/**
	 * Add the Sharing Intelligence submenu.
	 *
	 * Runs after the parent menu is added at the default priority.
	 *
	 * @action admin_menu, 11
	 */
	public function add_menu() {
		// Name the first submenu item, which WordPress otherwise titles after the parent.
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Share Buttons', 'sharethis-share-buttons' ),
			__( 'Share Buttons', 'sharethis-share-buttons' ),
			'manage_options',
			self::PARENT_SLUG
		);

		$this->hook_suffix = (string) add_submenu_page(
			self::PARENT_SLUG,
			__( 'Sharing Intelligence', 'sharethis-share-buttons' ),
			__( 'Sharing Intelligence', 'sharethis-share-buttons' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'display' )
		);
	}

	/**
	 * Enqueue the dashboard assets, on the dashboard page only.
	 *
	 * @action admin_enqueue_scripts
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( '' === $this->hook_suffix || $this->hook_suffix !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			ASSET_PREFIX . '-sharing-intelligence',
			DIR_URL . 'css/sharing-intelligence.css',
			array(),
			filemtime( DIR_PATH . 'css/sharing-intelligence.css' )
		);

		$state = $this->get_page_state();

		if ( 'ready' !== $state ) {
			return;
		}

		wp_enqueue_script(
			ASSET_PREFIX . '-sharing-intelligence',
			DIR_URL . 'js/sharing-intelligence.js',
			array(),
			filemtime( DIR_PATH . 'js/sharing-intelligence.js' ),
			true
		);

		// Send cached data with the page when it is fresh, saving a round trip.
		$cache = $this->get_fresh_cache();

		wp_add_inline_script(
			ASSET_PREFIX . '-sharing-intelligence',
			sprintf(
				'SharingIntelligence.boot( %s );',
				wp_json_encode(
					array(
						'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
						'action'   => 'sharethis_sharing_intelligence',
						'nonce'    => wp_create_nonce( self::MENU_SLUG ),
						'payload'  => null !== $cache ? $this->to_payload( $cache ) : null,
						'colors'   => $this->get_channel_colors(),
						'labels'   => $this->get_channel_labels(),
						'settings' => admin_url( 'admin.php?page=' . self::PARENT_SLUG ),
					)
				)
			)
		);
	}

	/**
	 * Display the dashboard page.
	 */
	public function display() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$state        = $this->get_page_state();
		$settings_url = admin_url( 'admin.php?page=' . self::PARENT_SLUG );

		include_once DIR_PATH . 'templates/sharing-intelligence/dashboard.php';
	}

	/**
	 * AJAX: return the analytics, fetching them when the cache is a day old.
	 *
	 * @action wp_ajax_sharethis_sharing_intelligence
	 */
	public function ajax_get_data() {
		check_ajax_referer( self::MENU_SLUG, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		}

		$state = $this->get_page_state();

		if ( 'ready' !== $state ) {
			wp_send_json_error( array( 'code' => $state ) );
		}

		$cache = $this->get_data();

		if ( ! empty( $cache['data'] ) ) {
			wp_send_json_success( $this->to_payload( $cache ) );
		}

		wp_send_json_error(
			array(
				'code' => isset( $cache['error'] ) ? $cache['error'] : 'request_failed',
			)
		);
	}

	/**
	 * Delete the cached analytics.
	 */
	public static function delete_cache() {
		delete_option( self::CACHE_OPTION );
		delete_transient( self::LOCK_OPTION );
		self::unlock();
	}

	/**
	 * Which version of the page to show.
	 *
	 * @return string One of 'demo', 'disconnected' or 'ready'.
	 */
	private function get_page_state() {
		if ( Plugin::isDemoMode() ) {
			return 'demo';
		}

		$credentials = $this->get_credentials();

		return null === $credentials ? 'disconnected' : 'ready';
	}

	/**
	 * The property id and secret.
	 *
	 * @return array|null Array with 'id' and 'secret', or null when not connected.
	 */
	private function get_credentials() {
		$property = get_option( 'sharethis_property_id' );

		if ( ! is_string( $property ) || false === strpos( $property, '-' ) ) {
			return null;
		}

		list( $id, $secret ) = explode( '-', $property, 2 );

		if ( '' === $id || '' === $secret ) {
			return null;
		}

		return array(
			'id'     => $id,
			'secret' => $secret,
		);
	}

	/**
	 * The cache, when it holds data for this property fetched in the last day.
	 *
	 * @return array|null
	 */
	private function get_fresh_cache() {
		$cache       = get_option( self::CACHE_OPTION );
		$credentials = $this->get_credentials();

		if (
			! is_array( $cache )
			|| empty( $cache['data'] )
			|| null === $credentials
			|| ! isset( $cache['property'], $cache['fetched_at'] )
			|| $cache['property'] !== $credentials['id']
			|| time() - (int) $cache['fetched_at'] >= DAY_IN_SECONDS
		) {
			return null;
		}

		return $cache;
	}

	/**
	 * The analytics: from the cache when it is less than a day old, otherwise
	 * fetched now. A failed fetch keeps the old data and is retried after a wait.
	 *
	 * @return array The cache: 'data' when there is any, 'error' when the last fetch failed.
	 */
	private function get_data() {
		$fresh = $this->get_fresh_cache();

		if ( null !== $fresh ) {
			return $fresh;
		}

		$credentials = $this->get_credentials();
		$cache       = get_option( self::CACHE_OPTION );
		$cache       = is_array( $cache ) && isset( $cache['property'] ) && $cache['property'] === $credentials['id']
			? $cache
			: array( 'property' => $credentials['id'] );

		if ( $this->in_backoff( $cache, $credentials ) ) {
			return $cache;
		}

		if ( ! $this->lock() ) {
			$cache['error'] = 'busy';

			return $cache;
		}

		$result = $this->fetch( $credentials );

		if ( is_array( $result ) ) {
			$cache = array(
				'property'   => $credentials['id'],
				'fetched_at' => time(),
				'data'       => $result,
			);
		} else {
			$cache['failed_at']   = time();
			$cache['error']       = $result;
			$cache['credentials'] = $this->credentials_hash( $credentials );
		}

		update_option( self::CACHE_OPTION, $cache, false );
		self::unlock( $this->lock_token );
		$this->lock_token = null;

		return $cache;
	}

	/**
	 * Whether the last fetch failed too recently to try again. Sign-in and
	 * verification errors wait less, and not at all once the credentials change.
	 *
	 * @param array $cache       The cache.
	 * @param array $credentials Property id and secret.
	 *
	 * @return bool
	 */
	private function in_backoff( $cache, $credentials ) {
		if ( ! isset( $cache['failed_at'], $cache['error'] ) ) {
			return false;
		}

		$elapsed = time() - (int) $cache['failed_at'];

		if ( 'request_failed' === $cache['error'] ) {
			return $elapsed < self::RETRY_AFTER;
		}

		if ( 'unauthorized' === $cache['error'] || 'unverified' === $cache['error'] ) {
			return $elapsed < self::AUTH_RETRY_AFTER
				&& isset( $cache['credentials'] )
				&& hash_equals( $cache['credentials'], $this->credentials_hash( $credentials ) );
		}

		return false;
	}

	/**
	 * A hash of the credentials, to notice when they change without storing the secret again.
	 *
	 * @param array $credentials Property id and secret.
	 *
	 * @return string
	 */
	private function credentials_hash( $credentials ) {
		return hash( 'sha256', wp_salt() . $credentials['id'] . '-' . $credentials['secret'] );
	}

	/**
	 * Take the fetch lock with an atomic insert, clearing one left for over a minute.
	 *
	 * @return bool Whether the lock was taken.
	 */
	private function lock() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) < %d",
				self::LOCK_OPTION,
				time() - MINUTE_IN_SECONDS
			)
		);

		$token = time() . ':' . wp_generate_password( 20, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$taken = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
				self::LOCK_OPTION,
				$token
			)
		);

		if ( 1 !== (int) $taken ) {
			return false;
		}

		$this->lock_token = $token;

		return true;
	}

	/**
	 * Release the fetch lock: only the given one, or any lock when no token is given.
	 *
	 * @param string|null $token The lock value to release.
	 */
	private static function unlock( $token = null ) {
		global $wpdb;

		$where = array( 'option_name' => self::LOCK_OPTION );

		if ( null !== $token ) {
			$where['option_value'] = $token;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->options, $where );
	}

	/**
	 * Fetch the Overview data from platform-api.
	 *
	 * @param array $credentials Property id and secret.
	 *
	 * @return array|string The data, or an error code.
	 */
	private function fetch( $credentials ) {
		$api = Plugin::getPlatformApiUrl();

		// The property gives the domain its analytics are recorded under.
		$response = wp_remote_get(
			add_query_arg(
				array(
					'id'     => rawurlencode( $credentials['id'] ),
					'secret' => rawurlencode( $credentials['secret'] ),
				),
				$api . '/v1.0/property/'
			),
			array( 'timeout' => self::PROPERTY_TIMEOUT )
		);

		$property = $this->decode( $response );

		if ( ! is_array( $property ) || empty( $property['domain'] ) ) {
			return is_string( $property ) ? $property : 'request_failed';
		}

		if ( isset( $property['verified'] ) && ! filter_var( $property['verified'], FILTER_VALIDATE_BOOLEAN ) ) {
			return 'unverified';
		}

		$domain  = strtolower( preg_replace( '/^www\./i', '', $property['domain'] ) );
		$ranges  = $this->get_ranges();
		$queries = array(
			'current'       => array( 'domain_counts', $ranges['current'] ),
			'previous'      => array( 'domain_counts', $ranges['previous'] ),
			'pages'         => array( 'event_top_urls', $ranges['current'] ),
			'previousPages' => array( 'event_top_urls', $ranges['previous'] ),
		);

		$requests = array();

		foreach ( $queries as $key => $query ) {
			$requests[ $key ] = array(
				'url' => add_query_arg(
					array(
						'id'         => rawurlencode( $credentials['id'] ),
						'secret'     => rawurlencode( $credentials['secret'] ),
						'domain'     => rawurlencode( $domain ),
						'start_date' => $query[1]['start'],
						'end_date'   => $query[1]['end'],
					),
					$api . '/v1.0/elasticsearch/' . $query[0]
				),
			);
		}

		$results = $this->get_multiple( $requests );

		foreach ( $results as $result ) {
			if ( ! is_array( $result ) ) {
				return $result;
			}
		}

		return array(
			'domain'        => $domain,
			'range'         => $ranges['current'],
			'previousRange' => $ranges['previous'],
			'current'       => $this->slim_domain_counts( $results['current'] ),
			'previous'      => $this->slim_domain_counts( $results['previous'] ),
			'pages'         => $this->slim_top_urls( $results['pages'], $results['previousPages'] ),
		);
	}

	/**
	 * Run GET requests in parallel, so a fetch takes as long as its slowest query.
	 * Honors the WordPress HTTP API's blocking, filters, proxy and debug hooks.
	 *
	 * @param array $requests Requests keyed by name, each with a 'url'.
	 *
	 * @return array Decoded bodies or error codes, keyed by name.
	 */
	private function get_multiple( $requests ) {
		$class = class_exists( '\WpOrg\Requests\Requests' ) ? '\WpOrg\Requests\Requests' : '\Requests';
		$out   = array();

		if ( ! class_exists( $class ) ) {
			$deadline = time() + self::QUERY_TIMEOUT;

			foreach ( $requests as $key => $request ) {
				$remaining   = $deadline - time();
				$out[ $key ] = 0 < $remaining
					? $this->decode( wp_remote_get( $request['url'], array( 'timeout' => $remaining ) ) )
					: 'request_failed';
			}

			return $out;
		}

		$http  = _wp_http_get_object();
		$batch = array();
		$args  = array();

		foreach ( $requests as $key => $request ) {
			$url          = $request['url'];
			$args[ $key ] = $this->request_args( $url );

			if ( $http->block_request( $url ) ) {
				$out[ $key ] = 'request_failed';
				continue;
			}

			$pre = apply_filters( 'pre_http_request', false, $args[ $key ], $url );

			if ( false !== $pre ) {
				$out[ $key ] = $this->decode( $pre );
				continue;
			}

			$batch[ $key ] = array(
				'url'     => $url,
				'headers' => $args[ $key ]['headers'],
				'options' => $this->requests_options( $args[ $key ], $url ),
			);
		}

		if ( empty( $batch ) ) {
			return $out;
		}

		$responses = call_user_func( array( $class, 'request_multiple' ), $batch, array() );

		foreach ( $batch as $key => $request ) {
			$response = isset( $responses[ $key ] ) ? $responses[ $key ] : null;

			if ( is_object( $response ) && isset( $response->status_code, $response->body ) ) {
				$headers = array();

				foreach ( $response->headers as $name => $value ) {
					$headers[ $name ] = $value;
				}

				$response = array(
					'headers'  => $headers,
					'body'     => $response->body,
					'response' => array(
						'code'    => (int) $response->status_code,
						'message' => get_status_header_desc( $response->status_code ),
					),
					'cookies'  => array(),
					'filename' => null,
				);
			} else {
				$response = new \WP_Error( 'http_request_failed', is_object( $response ) && method_exists( $response, 'getMessage' ) ? $response->getMessage() : 'request_failed' );
			}

			do_action( 'http_api_debug', $response, 'response', 'WpOrg\Requests\Requests', $args[ $key ], $request['url'] );

			if ( ! is_wp_error( $response ) ) {
				$response = apply_filters( 'http_response', $response, $args[ $key ], $request['url'] );
			}

			$out[ $key ] = $this->decode( $response );
		}

		return $out;
	}

	/**
	 * The arguments wp_remote_get would use for a URL, after the http_request_args filter.
	 *
	 * @param string $url The URL.
	 *
	 * @return array
	 */
	private function request_args( $url ) {
		$args = apply_filters(
			'http_request_args',
			array(
				'method'          => 'GET',
				'timeout'         => self::QUERY_TIMEOUT,
				'redirection'     => 5,
				'httpversion'     => '1.0',
				'user-agent'      => 'sharethis-share-buttons-wordpress/' . SHARETHIS_SHARE_BUTTONS_VERSION,
				'blocking'        => true,
				'headers'         => array(),
				'cookies'         => array(),
				'body'            => null,
				'sslverify'       => true,
				'sslcertificates' => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
				'stream'          => false,
				'filename'        => null,
			),
			$url
		);

		$args['headers'] = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();

		return $args;
	}

	/**
	 * Requests library options for a URL, matching what WP_Http sets.
	 *
	 * @param array  $args The filtered request arguments.
	 * @param string $url  The URL.
	 *
	 * @return array
	 */
	private function requests_options( $args, $url ) {
		$timeout = min( self::QUERY_TIMEOUT, (float) $args['timeout'] );
		$verify  = empty( $args['sslverify'] ) ? false : $args['sslcertificates'];
		$options = array(
			'timeout'          => $timeout,
			'connect_timeout'  => $timeout,
			'useragent'        => $args['user-agent'],
			'redirects'        => (int) $args['redirection'],
			'follow_redirects' => 0 < (int) $args['redirection'],
			'verify'           => apply_filters( 'https_ssl_verify', $verify, $url ),
		);

		$proxy = new \WP_HTTP_Proxy();

		if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
			$proxy_class      = class_exists( '\WpOrg\Requests\Proxy\Http' ) ? '\WpOrg\Requests\Proxy\Http' : '\Requests_Proxy_HTTP';
			$options['proxy'] = new $proxy_class( $proxy->host() . ':' . $proxy->port() );

			if ( $proxy->use_authentication() ) {
				$options['proxy']->use_authentication = true;
				$options['proxy']->user               = $proxy->username();
				$options['proxy']->pass               = $proxy->password();
			}
		}

		return $options;
	}

	/**
	 * Decode a platform-api response.
	 *
	 * @param array|\WP_Error $response The response.
	 *
	 * @return array|string The decoded body, or an error code.
	 */
	private function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			return 'request_failed';
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			$message = is_array( $body ) && isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : '';

			if ( 'unauthorized domain use' === $message ) {
				return 'unverified';
			}

			return 401 === $code ? 'unauthorized' : 'request_failed';
		}

		return is_array( $body ) ? $body : 'request_failed';
	}

	/**
	 * The current and previous 30 day windows, matching platform.sharethis.com.
	 *
	 * Ends yesterday, with a two hour lag so the last day is complete.
	 *
	 * @return array
	 */
	private function get_ranges() {
		$now = time() - 2 * HOUR_IN_SECONDS;
		$day = DAY_IN_SECONDS;
		$fmt = 'Ymd';

		return array(
			'current'  => array(
				'start' => gmdate( $fmt, $now - self::RANGE_DAYS * $day ),
				'end'   => gmdate( $fmt, $now - $day ),
			),
			'previous' => array(
				'start' => gmdate( $fmt, $now - 2 * self::RANGE_DAYS * $day ),
				'end'   => gmdate( $fmt, $now - ( self::RANGE_DAYS + 1 ) * $day ),
			),
		);
	}

	/**
	 * Keep only per-day, per-channel share and click counts.
	 *
	 * @param array $counts The domain_counts response.
	 *
	 * @return array Keyed by YYYYMMDD: array( 'share' => array( channel => n ), 'click' => ... ).
	 */
	private function slim_domain_counts( $counts ) {
		$out = array();

		foreach ( $counts as $date => $day ) {
			if ( ! preg_match( '/^\d{8}$/', (string) $date ) || ! is_array( $day ) ) {
				continue;
			}

			foreach ( array( 'share', 'click' ) as $event ) {
				$out[ $date ][ $event ] = array();

				if ( empty( $day[ $event ] ) || ! is_array( $day[ $event ] ) ) {
					continue;
				}

				foreach ( $day[ $event ] as $channel => $count ) {
					if ( 'total' !== $channel && is_numeric( $count ) ) {
						$out[ $date ][ $event ][ sanitize_key( $channel ) ] = (int) $count;
					}
				}
			}
		}

		ksort( $out );

		return $out;
	}

	/**
	 * Keep the shared page counts and the top pages.
	 *
	 * @param array $current  The event_top_urls response for this period.
	 * @param array $previous The event_top_urls response for the period before.
	 *
	 * @return array
	 */
	private function slim_top_urls( $current, $previous ) {
		$shares = isset( $current['share'] ) && is_array( $current['share'] ) ? $current['share'] : array();
		$top    = array();

		foreach ( array_slice( $shares, 0, self::TOP_PAGES ) as $row ) {
			$top[] = array(
				'title' => isset( $row['title'] ) ? sanitize_text_field( $row['title'] ) : '',
				'url'   => isset( $row['url'] ) ? esc_url_raw( $row['url'] ) : '',
				'count' => isset( $row['count'] ) ? (int) $row['count'] : 0,
			);
		}

		return array(
			'count'         => count( $shares ),
			'previousCount' => isset( $previous['share'] ) && is_array( $previous['share'] ) ? count( $previous['share'] ) : 0,
			'top'           => $top,
		);
	}

	/**
	 * What the page script receives.
	 *
	 * @param array $cache The cache.
	 *
	 * @return array
	 */
	private function to_payload( $cache ) {
		$payload              = $cache['data'];
		$payload['fetchedAt'] = (int) $cache['fetched_at'];

		$payload['stale']      = time() - (int) $cache['fetched_at'] >= DAY_IN_SECONDS;
		$payload['refreshing'] = isset( $cache['error'] ) && 'busy' === $cache['error'];

		return $payload;
	}

	/**
	 * Display names for channels whose key is not the name capitalized.
	 *
	 * @return array
	 */
	private function get_channel_labels() {
		return array(
			'chatgpt'         => 'ChatGPT',
			'copy'            => 'Copy Link',
			'googlebookmarks' => 'Google Bookmarks',
			'linkedin'        => 'LinkedIn',
			'sharethis'       => 'ShareThis',
			'sina'            => 'Weibo',
			'sms'             => 'SMS',
			'tiktok'          => 'TikTok',
			'twitter'         => 'X',
			'vk'              => 'VK',
			'wechat'          => 'WeChat',
			'whatsapp'        => 'WhatsApp',
			'yahoomail'       => 'Yahoo Mail',
		);
	}

	/**
	 * Channel colors: the plugin's own share button colors, keyed by the
	 * channel names analytics reports. Channels without a button fall back to gray.
	 *
	 * @return array
	 */
	private function get_channel_colors() {
		$colors = array();

		foreach ( $this->share_buttons->networks as $network => $info ) {
			if ( ! empty( $info['color'] ) ) {
				// Same name mapping the share button settings use.
				$colors[ str_replace( 'pocket', 'getpocket', Plugin::getPlatformName( $network ) ) ] = $info['color'];
			}
		}

		return $colors;
	}
}
