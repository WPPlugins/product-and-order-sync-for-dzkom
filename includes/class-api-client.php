<?php
/**
 * DZKOM API client.
 *
 * Uses the WordPress HTTP API (wp_safe_remote_get /
 * wp_safe_remote_post, F-01) — Plugin Handbook (D1), HTTP API
 * section. Auth is the "api-key" header. The Base URL is
 * administrator-configured and may be any public https host (no
 * hardcoded host allowlist); non-https URLs are refused here as
 * well as rejected when settings are saved, so the API key and
 * customer data are never sent over plain HTTP.
 * Endpoint and field details follow the DZKOM API documentation.
 *
 * The API key is never logged and never appears in any error message.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ApiClient.
 */
class ApiClient {

	/**
	 * Settings used for requests.
	 *
	 * @var array{base_url: string, shop_id: string, api_key: string}
	 */
	private $settings;

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	private $timeout = 30;

	/**
	 * Constructor.
	 *
	 * @param array $settings Settings array (base_url, shop_id, api_key).
	 */
	public function __construct( array $settings ) {
		$this->settings = array_merge(
			array(
				'base_url' => '',
				'shop_id'  => '',
				'api_key'  => '',
			),
			$settings
		);
	}

	/**
	 * Are the settings complete enough to call the API?
	 *
	 * @return bool
	 */
	public function is_configured() {
		return Settings::is_configured( $this->settings );
	}

	/**
	 * Fetch a page of products.
	 *
	 * GET /s/{shopId}/api/products?page=&limit=&q=
	 *
	 * @param int    $page     Page number (1-based).
	 * @param int    $per_page Products per page.
	 * @param string $search   Search keyword (sent as q). Empty for none.
	 * @return array|\WP_Error Array with items, page, limit, total — or WP_Error.
	 */
	public function get_products( $page = 1, $per_page = 20, $search = '' ) {
		$invalid = $this->base_url_error();
		if ( null !== $invalid ) {
			return $invalid;
		}

		$url = $this->build_url( 'products' );

		$url = add_query_arg(
			array(
				'page'  => max( 1, (int) $page ),
				'limit' => max( 1, min( 100, (int) $per_page ) ),
			),
			$url
		);

		if ( '' !== $search ) {
			// API doc: q is trimmed, max 100 characters.
			$search = function_exists( 'mb_substr' ) ? mb_substr( trim( (string) $search ), 0, 100, 'UTF-8' ) : substr( trim( (string) $search ), 0, 100 );
			if ( '' !== $search ) {
				$url = add_query_arg( 'q', $search, $url );
			}
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => $this->timeout,
				'headers' => $this->headers(),
			)
		);

		return $this->parse_response( $response, 'products' );
	}

	/**
	 * Push a new order to DZKOM.
	 *
	 * POST /s/{shopId}/api/orders
	 *
	 * @param array $payload Order payload (customer, items, totals, source).
	 * @return array|\WP_Error Decoded response data — or WP_Error.
	 */
	public function create_order( array $payload ) {
		$invalid = $this->base_url_error();
		if ( null !== $invalid ) {
			return $invalid;
		}

		$url = $this->build_url( 'orders' );

		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout' => $this->timeout,
				'headers' => array_merge(
					$this->headers(),
					array( 'Content-Type' => 'application/json' )
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		return $this->parse_response( $response, 'order' );
	}

	/**
	 * Refuse to call a non-https (or malformed) saved Base URL (F-01).
	 *
	 * Settings validation rejects such URLs on save, but a URL saved
	 * by an older version (e.g. http://) must not silently break or
	 * leak the key/PII over plain HTTP: the client fails with a clear
	 * error telling the administrator to update the saved URL. The
	 * saved settings themselves are left untouched.
	 *
	 * @return \WP_Error|null Error when the URL must not be called.
	 */
	private function base_url_error() {
		if ( null === Settings::validate_base_url( (string) $this->settings['base_url'] ) ) {
			return new \WP_Error(
				'dzkom_base_url_not_https',
				__( 'The saved API Base URL is not a valid https URL, so no request was sent. Update it to your https shop URL (e.g. https://www.dzkom.com/s/my-shop) in the DZKOM Sync settings and save.', 'product-and-order-sync-for-dzkom' )
			);
		}
		return null;
	}

	/**
	 * Build a shop-scoped API URL.
	 *
	 * The shop ID comes from the saved Shop ID when set, otherwise from
	 * the /s/{id} part of the Base URL (the shop URL, e.g.
	 * https://www.dzkom.com/s/23 — the settings screen no longer asks
	 * for a separate Shop ID). If the saved base URL already ends with
	 * /s/{shopId}, that suffix is stripped first so the URL is not doubled.
	 *
	 * @param string $resource 'products' or 'orders'.
	 * @return string Full URL.
	 */
	public function build_url( $resource ) {
		$base    = rtrim( (string) $this->settings['base_url'], '/' );
		$shop_id = $this->effective_shop_id();

		// Accept a base URL that already ends in /api (doc form
		// https://<domain>/s/<shopSlug>/api) without doubling it.
		if ( '/api' === substr( $base, -4 ) ) {
			$base = substr( $base, 0, -4 );
		}

		$suffix = '/s/' . $shop_id;
		if ( '' !== $shop_id && substr( $base, -strlen( $suffix ) ) === $suffix ) {
			$base = substr( $base, 0, -strlen( $suffix ) );
		}

		return $base . '/s/' . $shop_id . '/api/' . $resource;
	}

	/**
	 * The shop ID for requests: the saved Shop ID when set, otherwise the
	 * /s/{id} part of the Base URL.
	 *
	 * @return string Shop ID, or '' when neither source has one.
	 */
	private function effective_shop_id() {
		$shop_id = (string) $this->settings['shop_id'];

		if ( '' !== $shop_id ) {
			return $shop_id;
		}

		if ( preg_match( '#/s/([A-Za-z0-9][A-Za-z0-9_-]*)#', (string) $this->settings['base_url'], $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	/**
	 * Turn a DZKOM image path into an absolute URL.
	 *
	 * API image paths are relative, e.g. /uploads/products/abc.webp,
	 * and are resolved against the (https) Base URL origin. Absolute
	 * URLs must be https (F-03): an http:// or otherwise invalid
	 * absolute URL returns '' so the importer skips and logs it
	 * instead of sideloading it.
	 *
	 * @param string $path Image path from the API.
	 * @return string Absolute https image URL, or '' when invalid.
	 */
	public function image_url( $path ) {
		$path = trim( (string) $path );

		if ( '' === $path ) {
			return '';
		}

		if ( 0 === strpos( $path, '//' ) ) {
			$path = 'https:' . $path;
		}

		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $path ) ) {
			$parts = wp_parse_url( $path );
			if ( ! is_array( $parts ) || 'https' !== strtolower( isset( $parts['scheme'] ) ? (string) $parts['scheme'] : '' )
				|| empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return '';
			}
			return $path;
		}

		// Relative paths resolve against the saved Base URL, which
		// must itself be a valid https URL (F-01/F-03).
		if ( null === Settings::validate_base_url( (string) $this->settings['base_url'] ) ) {
			return '';
		}

		$base = rtrim( (string) $this->settings['base_url'], '/' );

		// Strip a trailing /s/{shopId} from the base URL for images too.
		$shop_id = $this->effective_shop_id();
		$suffix  = '/s/' . $shop_id;
		if ( '' !== $shop_id && substr( $base, -strlen( $suffix ) ) === $suffix ) {
			$base = substr( $base, 0, -strlen( $suffix ) );
		}

		return $base . '/' . ltrim( $path, '/' );
	}

	/**
	 * Request headers. The API key travels here only.
	 *
	 * @return array
	 */
	private function headers() {
		return array(
			'api-key' => (string) $this->settings['api_key'],
			'Accept'  => 'application/json',
		);
	}

	/**
	 * Decode a wp_remote_* response into data or a WP_Error.
	 *
	 * Error texts follow the DZKOM API documentation: 401 invalid key, 403 shop mismatch,
	 * 422 validation, 429 rate limited, 500 server error.
	 *
	 * @param array|\WP_Error $response Raw response.
	 * @param string          $context  'products' or 'order', for messages.
	 * @return array|\WP_Error
	 */
	private function parse_response( $response, $context ) {
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'dzkom_request_failed',
				sprintf(
					/* translators: %s: the HTTP error message. */
					__( 'Could not reach DZKOM: %s', 'product-and-order-sync-for-dzkom' ),
					$this->safe_text( $response->get_error_message(), 200 )
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		// success:false is a failure whatever the HTTP status says —
		// a 200/201 body reporting failure must never mark an order
		// as sent.
		if ( is_array( $data ) && isset( $data['success'] ) && false === $data['success'] ) {
			return new \WP_Error(
				'dzkom_api_' . $code,
				$this->error_text_for_code( $code, $data, $context ),
				array( 'status' => $code )
			);
		}

		if ( 200 === $code || 201 === $code ) {
			if ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) {
				return $data['data'];
			}

			if ( is_array( $data ) && ! isset( $data['data'] ) ) {
				return $data;
			}

			return new \WP_Error(
				'dzkom_bad_response',
				__( 'DZKOM returned a response that could not be read.', 'product-and-order-sync-for-dzkom' )
			);
		}

		return new \WP_Error(
			'dzkom_api_' . $code,
			$this->error_text_for_code( $code, $data, $context ),
			array( 'status' => $code )
		);
	}

	/**
	 * Human-readable error text for an API failure.
	 *
	 * The API's own message and field errors are included where present;
	 * the API key is never included.
	 *
	 * @param int    $code    HTTP status code.
	 * @param mixed  $data    Decoded response body.
	 * @param string $context 'products' or 'order'.
	 * @return string
	 */
	private function error_text_for_code( $code, $data, $context ) {
		$api_message = '';
		$field_text  = '';

		// F-08: API error text is sanitized and truncated before it
		// can reach order notes, meta, the log or a lower-privileged
		// user, in case the API echoes submitted values back.
		if ( is_array( $data ) ) {
			if ( ! empty( $data['message'] ) && is_string( $data['message'] ) ) {
				$api_message = $this->safe_text( $data['message'], 200 );
			}

			if ( ! empty( $data['errors'] ) && is_array( $data['errors'] ) ) {
				$parts = array();
				foreach ( $data['errors'] as $field => $detail ) {
					$parts[] = sanitize_key( (string) $field ) . ': '
						. $this->safe_text( is_string( $detail ) ? $detail : (string) wp_json_encode( $detail ), 120 );
					if ( count( $parts ) >= 5 ) {
						break;
					}
				}
				$field_text = $this->safe_text( implode( '; ', $parts ), 300 );
			}
		}

		switch ( $code ) {
			case 401:
				$text = __( 'Invalid API key (or the shop is missing for this key). Check the API Key and Base URL in the settings.', 'product-and-order-sync-for-dzkom' );
				break;
			case 403:
				$text = __( 'The API key is valid, but the shop in the Base URL does not match this key’s shop.', 'product-and-order-sync-for-dzkom' );
				break;
			case 422:
				$text = __( 'DZKOM rejected the request (validation failed).', 'product-and-order-sync-for-dzkom' );
				break;
			case 429:
				$text = __( 'Too many requests — DZKOM rate-limited the request. Try again later.', 'product-and-order-sync-for-dzkom' );
				break;
			case 500:
				$text = __( 'DZKOM server error. Try again later.', 'product-and-order-sync-for-dzkom' );
				break;
			default:
				$text = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'DZKOM request failed (HTTP %d).', 'product-and-order-sync-for-dzkom' ),
					$code
				);
		}

		if ( '' !== $api_message && false === stripos( $text, $api_message ) ) {
			$text .= ' ' . $api_message;
		}

		if ( '' !== $field_text ) {
			$text .= ' (' . $field_text . ')';
		}

		return $text;
	}

	/**
	 * Sanitized, length-capped plain text (F-08).
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 * @return string
	 */
	private static function short_text( $text, $max ) {
		$text = sanitize_text_field( (string) $text );
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			return mb_strlen( $text, 'UTF-8' ) > $max ? rtrim( mb_substr( $text, 0, $max, 'UTF-8' ) ) . '…' : $text;
		}
		return strlen( $text ) > $max ? rtrim( substr( $text, 0, $max ) ) . '…' : $text;
	}

	/**
	 * Redact secrets and echoed customer data from error text.
	 *
	 * Review fix (2026-12-20): an API error may echo the submitted
	 * API key or customer details back. Nothing derived from an API
	 * error may be stored (order note/meta, log, transient) or
	 * returned (AJAX, settings notice) before this redaction runs.
	 * The configured key value is removed wherever it appears;
	 * common secret shapes (api-key/Bearer/token/secret/password
	 * assignments and dzk_live_-style keys), email addresses and
	 * phone-like sequences (9+ digits) are masked as well.
	 *
	 * @param string $text    Error text.
	 * @param string $api_key Configured API key, when known.
	 * @return string Redacted, sanitized text.
	 */
	public static function redact_error_text( $text, $api_key = '' ) {
		$text = sanitize_text_field( (string) $text );

		$api_key = trim( (string) $api_key );
		if ( '' !== $api_key ) {
			$text = str_replace(
				array( $api_key, rawurlencode( $api_key ) ),
				'[redacted]',
				$text
			);
		}

		$text = preg_replace(
			'/\b(api[-_ ]?key|authorization|access[-_ ]?token|token|secret|password)\b\s*[:=]\s*[^\s,;]+/i',
			'$1: [redacted]',
			$text
		);
		$text = preg_replace( '/\bBearer\s+[^\s,;]+/i', 'Bearer [redacted]', $text );
		$text = preg_replace(
			'/\b(api[-_ ]?key|token|secret|password)\b\s+(?:is\s+)?[A-Za-z0-9][A-Za-z0-9_-]{11,}\b/i',
			'$1 [redacted]',
			$text
		);
		$text = preg_replace( '/\bdzk_(?:live|test)_[A-Za-z0-9_-]+\b/', '[redacted]', $text );
		$text = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[redacted email]', $text );
		$text = preg_replace_callback(
			'/\+?\d[\d\s().\-]{7,}\d/',
			static function ( $matches ) {
				$digits = preg_replace( '/\D/', '', $matches[0] );
				return strlen( $digits ) >= 9 ? '[redacted phone]' : $matches[0];
			},
			$text
		);

		return trim( (string) $text );
	}

	/**
	 * Redacted, length-capped error text using the configured key.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 * @return string
	 */
	private function safe_text( $text, $max ) {
		return self::short_text(
			self::redact_error_text( $text, isset( $this->settings['api_key'] ) ? (string) $this->settings['api_key'] : '' ),
			$max
		);
	}

	/**
	 * Plain error message from a WP_Error returned by this client.
	 *
	 * Always redacted (configured key, secret shapes, echoed email/
	 * phone) and capped, so every caller — order notes/meta, log,
	 * transient, AJAX, settings notices — stores/returns safe text.
	 *
	 * @param \WP_Error $error Error object.
	 * @return string
	 */
	public function error_message( \WP_Error $error ) {
		return $this->safe_text( $error->get_error_message(), 500 );
	}
}
