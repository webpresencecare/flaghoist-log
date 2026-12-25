<?php
/**
 * Small helpers for addresses and dates used everywhere.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Address and date helpers.
 */
final class Urls {

	/**
	 * An http or https address without its fragment, or ''.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function normalize( string $url ): string {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		$hash = strpos( $url, '#' );
		return false === $hash ? $url : substr( $url, 0, $hash );
	}

	/**
	 * Sanitises then normalises an address (for storage).
	 *
	 * @param mixed $url Address.
	 * @return string
	 */
	public static function clean( $url ): string {
		return is_string( $url ) ? self::normalize( esc_url_raw( trim( $url ) ) ) : '';
	}

	/**
	 * The first http(s) address in a plain text.
	 *
	 * @param string $text Text (HTML is read as text: use Entry::html_to_text() first for markup).
	 * @return string
	 */
	public static function first_in_text( string $text ): string {
		if ( ! preg_match_all( '#https?://[^\s<>"]+#i', $text, $matches ) ) {
			return '';
		}
		foreach ( $matches[0] as $candidate ) {
			$url = self::normalize( rtrim( $candidate, '.,;:!?\'")]}' ) );
			if ( '' !== $url ) {
				return $url;
			}
		}
		return '';
	}

	/**
	 * A date as ISO 8601 in UTC (`Y-m-d\TH:i:s\Z`), or '' when it cannot be read.
	 *
	 * @param string $date Date.
	 * @return string
	 */
	public static function iso_date( string $date ): string {
		if ( '' === trim( $date ) ) {
			return '';
		}
		try {
			$parsed = new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return '';
		}
		return $parsed->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * The host of an address, without `www.`.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) ? (string) preg_replace( '/^www\./i', '', $host ) : '';
	}
}
