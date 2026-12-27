<?php
/**
 * Shared logging for the Product and Order Sync for DZKOM plugin.
 *
 * Keeps a short log (last 50 entries) in a WordPress option so failures
 * are visible to the admin on the plugin settings page. Nothing secret
 * is ever written here — no API key, no request headers.
 *
 * @package Product_And_Order_Sync_For_DZKOM
 */

namespace DZKOM_WooCommerce_Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trait LogsErrors.
 */
trait LogsErrors {

	/**
	 * Maximum number of log entries kept.
	 *
	 * @var int
	 */
	private $log_max_entries = 50;

	/**
	 * Maximum length of one stored log message (F-08/F-16).
	 *
	 * @var int
	 */
	private $log_max_message_length = 500;

	/**
	 * Add one entry to the plugin log.
	 *
	 * Messages are sanitized and capped at 500 characters (F-08/F-16)
	 * so a huge or PII-echoing API error body can never bloat the log
	 * option or be stored verbatim.
	 *
	 * @param string $type    Short type, e.g. 'order', 'import', 'connection'.
	 * @param string $message Human-readable message. Must not contain secrets.
	 */
	protected function log_error( $type, $message ) {
		// Review fix: redact secrets/echoed PII at the storage
		// boundary too, whatever the caller passed in.
		$message = ApiClient::redact_error_text( (string) $message, self::configured_api_key() );
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $message, 'UTF-8' ) > $this->log_max_message_length ) {
				$message = rtrim( mb_substr( $message, 0, $this->log_max_message_length, 'UTF-8' ) );
			}
		} elseif ( strlen( $message ) > $this->log_max_message_length ) {
			$message = rtrim( substr( $message, 0, $this->log_max_message_length ) );
		}

		$log = get_option( DZKOM_WOO_SYNC_LOG_OPTION, array() );

		if ( ! is_array( $log ) ) {
			$log = array();
		}

		$log[] = array(
			'time'    => current_time( 'mysql' ),
			'type'    => sanitize_key( $type ),
			'message' => $message,
		);

		// Keep only the newest entries.
		if ( count( $log ) > $this->log_max_entries ) {
			$log = array_slice( $log, - $this->log_max_entries );
		}

		update_option( DZKOM_WOO_SYNC_LOG_OPTION, $log, false );
	}

	/**
	 * Sanitized one-line summary of an exception for the log (F-08).
	 *
	 * Raw exception bodies are never stored or shown to users: only
	 * the exception class and a short sanitized excerpt are kept.
	 *
	 * @param \Throwable $e Exception.
	 * @return string
	 */
	protected function exception_summary( $e ) {
		$excerpt = ApiClient::redact_error_text( (string) $e->getMessage(), self::configured_api_key() );
		if ( strlen( $excerpt ) > 200 ) {
			$excerpt = rtrim( substr( $excerpt, 0, 200 ) ) . '…';
		}
		return get_class( $e ) . ( '' !== $excerpt ? ': ' . $excerpt : '' );
	}

	/**
	 * The configured API key, for redaction only (never logged).
	 *
	 * @return string
	 */
	private static function configured_api_key() {
		if ( ! defined( 'DZKOM_WOO_SYNC_OPTION' ) ) {
			return '';
		}
		$settings = get_option( DZKOM_WOO_SYNC_OPTION, array() );
		return is_array( $settings ) && isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
	}

	/**
	 * Read the whole plugin log, newest first.
	 *
	 * @return array[] Log entries.
	 */
	protected function get_log_entries() {
		$log = get_option( DZKOM_WOO_SYNC_LOG_OPTION, array() );

		if ( ! is_array( $log ) ) {
			return array();
		}

		return array_reverse( $log );
	}
}
