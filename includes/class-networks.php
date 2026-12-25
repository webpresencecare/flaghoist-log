<?php
/**
 * Networks: one per protocol and place the site owner posts to ("Fediverse", "Bluesky", "LinkedIn page"...). Each is a
 * term of the public network taxonomy (its archive is `/network/<key>/`); its key is the term's slug; its fields are
 * term meta. Never created automatically: the site owner (or an importer, after asking) creates them.
 *
 * Code decides what a network can do from its protocol (`publisher`), never from its key or label, which are free text.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Error;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes networks.
 *
 * @phpstan-type Network array{id: int, network_key: string, label: string, publisher: string, handle_style: string, url_template: string, example: string, content_style: string, icon: string, icon_image: int}
 */
final class Networks {

	/** Protocols (the `publisher` field). */
	public const PROTOCOLS = array( '', 'fediverse', 'bluesky', 'linkedin', 'facebook', 'wordpress' );

	/** Protocols where a reply is a real reply on the platform. */
	public const REPLY_PROTOCOLS = array( 'fediverse', 'bluesky', 'linkedin', 'facebook' );

	/** How handles are written: `simple` (a name in an address pattern), `fediverse` (user@server), `free_url`. */
	public const HANDLE_STYLES = array( 'simple', 'fediverse', 'free_url' );

	/** Term meta keys, by field. */
	private const META = array(
		'publisher'     => '_flaghoist_log_publisher',
		'handle_style'  => '_flaghoist_log_handle_style',
		'url_template'  => '_flaghoist_log_url_template',
		'example'       => '_flaghoist_log_example',
		'content_style' => '_flaghoist_log_content_style',
		'icon'          => '_flaghoist_log_icon',
		'icon_image'    => '_flaghoist_log_icon_image',
	);

	/**
	 * Labels of the protocols.
	 *
	 * @return array<string, string>
	 */
	public static function protocol_labels(): array {
		return array(
			''          => __( 'Other (no built-in support)', 'flaghoist-log' ),
			'fediverse' => __( 'Fediverse (Mastodon-compatible API)', 'flaghoist-log' ),
			'bluesky'   => __( 'AT Protocol (Bluesky and compatible providers)', 'flaghoist-log' ),
			'linkedin'  => __( 'LinkedIn', 'flaghoist-log' ),
			'facebook'  => __( 'Facebook', 'flaghoist-log' ),
			'wordpress' => __( 'WordPress site', 'flaghoist-log' ),
		);
	}

	/**
	 * Every network, by label.
	 *
	 * @return list<Network>
	 */
	public static function get_all(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomies::NETWORK,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		return is_array( $terms ) ? array_values( array_map( array( __CLASS__, 'from_term' ), array_filter( $terms, static fn( $term ): bool => $term instanceof WP_Term ) ) ) : array();
	}

	/**
	 * A network by id (term id).
	 *
	 * @param int $id Network id.
	 * @return Network|null
	 */
	public static function get( int $id ): ?array {
		$term = $id > 0 ? get_term( $id, Taxonomies::NETWORK ) : null;
		return $term instanceof WP_Term ? self::from_term( $term ) : null;
	}

	/**
	 * A network by key.
	 *
	 * @param string $key Network key.
	 * @return Network|null
	 */
	public static function get_by_key( string $key ): ?array {
		$key  = sanitize_key( $key );
		$term = '' !== $key ? get_term_by( 'slug', $key, Taxonomies::NETWORK ) : false;
		return $term instanceof WP_Term ? self::from_term( $term ) : null;
	}

	/**
	 * A network's fields from its term.
	 *
	 * @param WP_Term $term Term.
	 * @return Network
	 */
	public static function from_term( WP_Term $term ): array {
		$meta  = static fn( string $field ): string => (string) get_term_meta( $term->term_id, self::META[ $field ], true );
		$image = (int) $meta( 'icon_image' );
		return array(
			'id'            => (int) $term->term_id,
			'network_key'   => $term->slug,
			'label'         => $term->name,
			'publisher'     => in_array( $meta( 'publisher' ), self::PROTOCOLS, true ) ? $meta( 'publisher' ) : '',
			'handle_style'  => in_array( $meta( 'handle_style' ), self::HANDLE_STYLES, true ) ? $meta( 'handle_style' ) : 'simple',
			'url_template'  => $meta( 'url_template' ),
			'example'       => $meta( 'example' ),
			'content_style' => Content_Styles::sanitize_key_or_default( $meta( 'content_style' ) ),
			'icon'          => $meta( 'icon' ),
			'icon_image'    => ( $image > 0 && wp_attachment_is_image( $image ) ) ? $image : 0,
		);
	}

	/**
	 * Cleans a network's fields. Unknown fields are dropped; missing ones keep their default.
	 *
	 * @param array<string, mixed> $data Fields.
	 * @return array{network_key: string, label: string, publisher: string, handle_style: string, url_template: string, example: string, content_style: string, icon: string}
	 */
	public static function sanitize( array $data ): array {
		$publisher = is_string( $data['publisher'] ?? null ) && in_array( $data['publisher'], self::PROTOCOLS, true ) ? $data['publisher'] : '';
		$style     = is_string( $data['handle_style'] ?? null ) && in_array( $data['handle_style'], self::HANDLE_STYLES, true ) ? $data['handle_style'] : 'simple';
		return array(
			'network_key'   => sanitize_key( (string) ( $data['network_key'] ?? '' ) ),
			'label'         => trim( sanitize_text_field( (string) ( $data['label'] ?? '' ) ) ),
			'publisher'     => $publisher,
			'handle_style'  => $style,
			'url_template'  => self::sanitize_url_template( (string) ( $data['url_template'] ?? '' ) ),
			'example'       => sanitize_text_field( (string) ( $data['example'] ?? '' ) ),
			'content_style' => Content_Styles::sanitize_key_or_default( (string) ( $data['content_style'] ?? '' ) ),
			'icon'          => sanitize_key( (string) ( $data['icon'] ?? '' ) ),
		);
	}

	/**
	 * Creates a network.
	 *
	 * @param array<string, mixed> $data Fields; `network_key` and `label` required.
	 * @return int|WP_Error New network id.
	 */
	public static function insert( array $data ) {
		$clean = self::sanitize( $data );
		if ( '' === $clean['network_key'] || '' === $clean['label'] ) {
			return new WP_Error( 'flaghoist_log_invalid_network', __( 'A network needs a key and a label.', 'flaghoist-log' ) );
		}
		if ( self::get_by_key( $clean['network_key'] ) ) {
			return new WP_Error( 'flaghoist_log_network_exists', __( 'A network with that key already exists.', 'flaghoist-log' ) );
		}
		if ( isset( $data['content_style'] ) && '' !== $data['content_style'] && ! Content_Styles::exists( $data['content_style'] ) ) {
			return new WP_Error( 'flaghoist_log_invalid_content_style', __( 'That content style is not registered.', 'flaghoist-log' ) );
		}
		$term = wp_insert_term( $clean['label'], Taxonomies::NETWORK, array( 'slug' => $clean['network_key'] ) );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		self::write_meta( (int) $term['term_id'], $clean );
		/**
		 * Fires after a network was created or changed.
		 *
		 * @param int                  $id   Network id.
		 * @param array<string, mixed> $data The fields given.
		 */
		do_action( 'flaghoist_log_network_saved', (int) $term['term_id'], $data );
		return (int) $term['term_id'];
	}

	/**
	 * Changes a network: only the fields given (a field nobody knows is never wiped).
	 *
	 * @param int                  $id   Network id.
	 * @param array<string, mixed> $data Fields.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ) {
		$existing = self::get( $id );
		if ( ! $existing ) {
			return new WP_Error( 'flaghoist_log_no_network', __( 'That network does not exist.', 'flaghoist-log' ) );
		}
		$clean = self::sanitize( array_merge( $existing, $data ) );
		if ( '' === $clean['network_key'] || '' === $clean['label'] ) {
			return new WP_Error( 'flaghoist_log_invalid_network', __( 'A network needs a key and a label.', 'flaghoist-log' ) );
		}
		$other = self::get_by_key( $clean['network_key'] );
		if ( $other && $other['id'] !== $id ) {
			return new WP_Error( 'flaghoist_log_network_exists', __( 'A network with that key already exists.', 'flaghoist-log' ) );
		}
		$result = wp_update_term(
			$id,
			Taxonomies::NETWORK,
			array(
				'name' => $clean['label'],
				'slug' => $clean['network_key'],
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::write_meta( $id, $clean );
		if ( $clean['network_key'] !== $existing['network_key'] ) {
			// The entries' copy of the key (duplicate index) follows.
			self::restamp_entries( $id, $clean['network_key'] );
		}
		/** This action is documented in includes/class-networks.php */
		do_action( 'flaghoist_log_network_saved', $id, $data );
		return true;
	}

	/**
	 * Deletes a network that nothing uses.
	 *
	 * @param int $id Network id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'flaghoist_log_no_network', __( 'That network does not exist.', 'flaghoist-log' ) );
		}
		$accounts = count( Accounts::get_all( array( 'network_id' => $id ) ) );
		/**
		 * Filters how many other things use a network (a publisher's contacts): a used network cannot be deleted.
		 *
		 * @param int $count      Count.
		 * @param int $network_id Network id.
		 */
		$other = (int) apply_filters( 'flaghoist_log_network_other_uses', 0, $id );
		if ( $accounts > 0 || $other > 0 ) {
			return new WP_Error(
				'flaghoist_log_network_in_use',
				sprintf(
					/* translators: 1: number of accounts, 2: number of other uses (a publisher's contacts). */
					__( 'This network is still used by %1$d account(s) and %2$d other item(s). Remove those first.', 'flaghoist-log' ),
					$accounts,
					$other
				)
			);
		}
		$result = wp_delete_term( $id, Taxonomies::NETWORK );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Writes the fields' term meta.
	 *
	 * @param int                  $id    Term id.
	 * @param array<string, mixed> $clean Clean fields.
	 * @return void
	 */
	private static function write_meta( int $id, array $clean ): void {
		foreach ( array( 'publisher', 'handle_style', 'url_template', 'example', 'content_style', 'icon' ) as $field ) {
			update_term_meta( $id, self::META[ $field ], (string) $clean[ $field ] );
		}
	}

	/**
	 * After a key change: every entry of the network gets the new key, and the duplicate index is rebuilt.
	 *
	 * @param int    $id  Network id.
	 * @param string $key New key.
	 * @return void
	 */
	private static function restamp_entries( int $id, string $key ): void {
		$ids = get_posts(
			array(
				'post_type'      => Post_Type::NAME,
				'post_status'    => array_keys( get_post_stati() ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a rare admin action.
					array(
						'taxonomy' => Taxonomies::NETWORK,
						'terms'    => array( $id ),
					),
				),
			)
		);
		foreach ( $ids as $post_id ) {
			Entry::stamp_network_key( (int) $post_id, $key );
		}
		Remote_Ids::rebuild();
	}

	/**
	 * Keeps `{handle}` in an address pattern while sanitising it.
	 *
	 * @param string $template Pattern, for example `https://bsky.app/profile/{handle}`.
	 * @return string
	 */
	public static function sanitize_url_template( string $template ): string {
		if ( '' === trim( $template ) ) {
			return '';
		}
		$token = 'flaghoist-log-handle-placeholder';
		return str_replace( $token, '{handle}', esc_url_raw( str_replace( '{handle}', $token, trim( $template ) ) ) );
	}

	/**
	 * Whether a reply on this network is a real reply on the platform.
	 *
	 * @param array<string, mixed> $network Network.
	 * @return bool
	 */
	public static function supports_reply( array $network ): bool {
		return in_array( $network['publisher'] ?? '', self::REPLY_PROTOCOLS, true );
	}

	/**
	 * Sets (or with 0 removes) a network's icon picture.
	 *
	 * @param int $id            Network id.
	 * @param int $attachment_id Image attachment id, or 0.
	 * @return bool
	 */
	public static function set_icon_image( int $id, int $attachment_id ): bool {
		if ( $id < 1 || ! self::get( $id ) ) {
			return false;
		}
		if ( 0 === $attachment_id ) {
			delete_term_meta( $id, self::META['icon_image'] );
			return true;
		}
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return false;
		}
		update_term_meta( $id, self::META['icon_image'], $attachment_id );
		return true;
	}

	/**
	 * Attachment ids used as network icons (they are never deleted with an entry).
	 *
	 * @return list<int>
	 */
	public static function icon_image_ids(): array {
		return array_values( array_filter( array_map( static fn( array $network ): int => $network['icon_image'], self::get_all() ) ) );
	}
}
