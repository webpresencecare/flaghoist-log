<?php
/**
 * Settings.
 *
 * Each site where the timeline runs has its own (option OPTION): where the timeline lives (the keys `wall_slug` and
 * `wall_location`: the timeline is `wall` in the code), the archives' address words, the kinds left out of the
 * unfiltered feed, whether log posts have RSS feeds, and whether uninstalling deletes this site's timeline. Activated
 * for the whole network, the network also has one setting (NETWORK_OPTION): whether uninstalling deletes the timeline
 * on every site.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, checks and saves the settings.
 *
 * @phpstan-type Bases array{network: string, project: string, kind: string, hashtag: string, language: string}
 * @phpstan-type Values array{wall_slug: string, wall_location: string, hidden_kinds: list<string>, feeds: bool, bases: Bases, delete_data: bool}
 * @phpstan-type NetworkValues array{delete_data: bool}
 */
final class Settings {

	/** Each site's option. */
	public const OPTION = 'flaghoist_log_settings';

	/** The network's option (activated for the whole network only). */
	public const NETWORK_OPTION = 'flaghoist_log_network';

	/** Where the timeline lives: its own address (`section`), or the site's main content (`main`). */
	public const LOCATIONS = array( 'section', 'main' );

	/**
	 * Default address words (English; the site owner may change them).
	 *
	 * @return Bases
	 */
	public static function default_bases(): array {
		return array(
			'network'  => 'network',
			'project'  => 'project',
			'kind'     => 'kind',
			'hashtag'  => 'hashtag',
			'language' => 'language',
		);
	}

	/**
	 * Default values.
	 *
	 * @return Values
	 */
	public static function defaults(): array {
		return array(
			'wall_slug'     => 'timeline',
			'wall_location' => 'section',
			'hidden_kinds'  => array(),
			'feeds'         => true,
			'bases'         => self::default_bases(),
			'delete_data'   => false,
		);
	}

	/**
	 * The current site's settings.
	 *
	 * @return Values
	 */
	public static function values(): array {
		$stored = get_option( self::OPTION );
		return self::sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Cleans settings; missing or invalid values take their default.
	 *
	 * @param array<string, mixed> $input Values.
	 * @return Values
	 */
	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		$slug     = sanitize_title( (string) ( $input['wall_slug'] ?? '' ) );
		$location = (string) ( $input['wall_location'] ?? '' );
		$kinds    = array();
		foreach ( (array) ( $input['hidden_kinds'] ?? array() ) as $kind ) {
			if ( is_string( $kind ) && Taxonomies::is_valid_kind( $kind ) && ! in_array( $kind, $kinds, true ) ) {
				$kinds[] = $kind;
			}
		}
		$bases = self::default_bases();
		$given = is_array( $input['bases'] ?? null ) ? $input['bases'] : array();
		foreach ( array_keys( $bases ) as $key ) {
			$word = sanitize_title( (string) ( $given[ $key ] ?? '' ) );
			if ( '' !== $word ) {
				$bases[ $key ] = $word;
			}
		}
		return array(
			'wall_slug'     => '' !== $slug ? $slug : $defaults['wall_slug'],
			'wall_location' => in_array( $location, self::LOCATIONS, true ) ? $location : $defaults['wall_location'],
			'hidden_kinds'  => $kinds,
			// On unless switched off: sites that saved their settings before this one existed keep their feeds.
			'feeds'         => array_key_exists( 'feeds', $input ) ? wp_validate_boolean( $input['feeds'] ) : $defaults['feeds'],
			'bases'         => $bases,
			'delete_data'   => ! empty( $input['delete_data'] ),
		);
	}

	/**
	 * Saves the current site's settings (the fields given; others kept). Address changes flush the rewrite rules on
	 * the next request.
	 *
	 * @param array<string, mixed> $input Values.
	 * @return Values What was saved.
	 */
	public static function update( array $input ): array {
		$old   = self::values();
		$input = array_merge( $old, $input );
		if ( isset( $input['bases'] ) && is_array( $input['bases'] ) ) {
			$input['bases'] = array_merge( $old['bases'], $input['bases'] );
		}
		$new = self::sanitize( $input );
		update_option( self::OPTION, $new );
		if ( $new['wall_slug'] !== $old['wall_slug'] || $new['bases'] !== $old['bases'] || $new['wall_location'] !== $old['wall_location'] ) {
			Schema::request_flush();
		}
		return $new;
	}

	/**
	 * Records the timeline's address word on a site that has none saved, so a change of the default does not move it.
	 *
	 * @param string $slug Address word in use until now.
	 * @return void
	 */
	public static function keep_address( string $slug ): void {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		if ( empty( $stored['wall_slug'] ) ) {
			$stored['wall_slug'] = sanitize_title( $slug );
			update_option( self::OPTION, $stored );
		}
	}

	/**
	 * The timeline's address word.
	 *
	 * @return string
	 */
	public static function wall_slug(): string {
		return self::values()['wall_slug'];
	}

	/**
	 * An archive's address word.
	 *
	 * @param string $key network, project, kind, hashtag or language.
	 * @return string
	 */
	public static function base( string $key ): string {
		$bases = self::values()['bases'];
		return $bases[ $key ] ?? $key;
	}

	/**
	 * Where the timeline lives: `section` or `main`.
	 *
	 * @return string
	 */
	public static function wall_location(): string {
		return self::values()['wall_location'];
	}

	/**
	 * Kinds left out of the unfiltered feed.
	 *
	 * @return list<string>
	 */
	public static function hidden_kinds(): array {
		return self::values()['hidden_kinds'];
	}

	// Network.

	/**
	 * Whether the plugin is activated for the whole network.
	 *
	 * @return bool
	 */
	public static function network_wide(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active_for_network( plugin_basename( FLAGHOIST_LOG_FILE ) );
	}

	/**
	 * The network's settings.
	 *
	 * @return NetworkValues
	 */
	public static function network_values(): array {
		$stored = is_multisite() ? get_site_option( self::NETWORK_OPTION ) : false;
		return array( 'delete_data' => is_array( $stored ) && ! empty( $stored['delete_data'] ) );
	}

	/**
	 * Saves the network's settings.
	 *
	 * @param array<string, mixed> $input Values.
	 * @return NetworkValues
	 */
	public static function update_network( array $input ): array {
		$values = array( 'delete_data' => ! empty( $input['delete_data'] ) );
		update_site_option( self::NETWORK_OPTION, $values );
		return $values;
	}
}
