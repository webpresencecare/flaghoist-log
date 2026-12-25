<?php
/**
 * Projects (called workspaces in the code): the brands or projects accounts belong to ("My blog", "Acme Studio").
 * Each is a term of the public project taxonomy (its archive is `/project/<slug>/`), with a colour in term meta.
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
 * Reads and writes projects.
 *
 * @phpstan-type Workspace array{id: int, name: string, slug: string, color: string}
 */
final class Workspaces {

	/** Term meta: the project's colour (`#rrggbb` or empty). */
	public const COLOR_META = '_flaghoist_log_color';

	/**
	 * Every project, by name.
	 *
	 * @return list<Workspace>
	 */
	public static function get_all(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomies::WORKSPACE,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		return is_array( $terms ) ? array_values( array_map( array( __CLASS__, 'from_term' ), array_filter( $terms, static fn( $term ): bool => $term instanceof WP_Term ) ) ) : array();
	}

	/**
	 * A project by id (term id).
	 *
	 * @param int $id Project id.
	 * @return Workspace|null
	 */
	public static function get( int $id ): ?array {
		$term = $id > 0 ? get_term( $id, Taxonomies::WORKSPACE ) : null;
		return $term instanceof WP_Term ? self::from_term( $term ) : null;
	}

	/**
	 * A project's fields from its term.
	 *
	 * @param WP_Term $term Term.
	 * @return Workspace
	 */
	public static function from_term( WP_Term $term ): array {
		return array(
			'id'    => (int) $term->term_id,
			'name'  => $term->name,
			'slug'  => $term->slug,
			'color' => (string) sanitize_hex_color( (string) get_term_meta( $term->term_id, self::COLOR_META, true ) ),
		);
	}

	/**
	 * Creates a project.
	 *
	 * @param array<string, mixed> $data `name` (required), `slug`, `color`.
	 * @return int|WP_Error New project id.
	 */
	public static function insert( array $data ) {
		$name = trim( sanitize_text_field( (string) ( $data['name'] ?? '' ) ) );
		if ( '' === $name ) {
			return new WP_Error( 'flaghoist_log_invalid_workspace', __( 'A project needs a name.', 'flaghoist-log' ) );
		}
		$slug = sanitize_title( (string) ( $data['slug'] ?? '' ) );
		$term = wp_insert_term( $name, Taxonomies::WORKSPACE, '' !== $slug ? array( 'slug' => $slug ) : array() );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		self::write_color( (int) $term['term_id'], $data['color'] ?? '' );
		return (int) $term['term_id'];
	}

	/**
	 * Changes a project: only the fields given.
	 *
	 * @param int                  $id   Project id.
	 * @param array<string, mixed> $data Fields.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ) {
		$existing = self::get( $id );
		if ( ! $existing ) {
			return new WP_Error( 'flaghoist_log_no_workspace', __( 'That project does not exist.', 'flaghoist-log' ) );
		}
		$args = array();
		if ( isset( $data['name'] ) ) {
			$name = trim( sanitize_text_field( (string) $data['name'] ) );
			if ( '' === $name ) {
				return new WP_Error( 'flaghoist_log_invalid_workspace', __( 'A project needs a name.', 'flaghoist-log' ) );
			}
			$args['name'] = $name;
		}
		if ( isset( $data['slug'] ) && '' !== sanitize_title( (string) $data['slug'] ) ) {
			$args['slug'] = sanitize_title( (string) $data['slug'] );
		}
		if ( $args ) {
			$result = wp_update_term( $id, Taxonomies::WORKSPACE, $args );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		if ( array_key_exists( 'color', $data ) ) {
			self::write_color( $id, $data['color'] );
		}
		return true;
	}

	/**
	 * Deletes a project no account uses.
	 *
	 * @param int $id Project id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'flaghoist_log_no_workspace', __( 'That project does not exist.', 'flaghoist-log' ) );
		}
		$accounts = count( Accounts::get_all( array( 'workspace_id' => $id ) ) );
		/**
		 * Filters how many other things use a project (a publisher's posts): a used project cannot be deleted.
		 *
		 * @param int $count        Count.
		 * @param int $workspace_id Project id.
		 */
		$other = (int) apply_filters( 'flaghoist_log_workspace_other_uses', 0, $id );
		if ( $accounts > 0 || $other > 0 ) {
			return new WP_Error(
				'flaghoist_log_workspace_in_use',
				sprintf(
					/* translators: 1: number of accounts, 2: number of other uses (a publisher's posts). */
					__( 'This project still has %1$d account(s) and %2$d other item(s). Remove those first.', 'flaghoist-log' ),
					$accounts,
					$other
				)
			);
		}
		$result = wp_delete_term( $id, Taxonomies::WORKSPACE );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Saves a colour, or removes it when it is not `#rrggbb`.
	 *
	 * @param int   $id    Project id.
	 * @param mixed $color Colour.
	 * @return void
	 */
	private static function write_color( int $id, $color ): void {
		if ( $id < 1 ) {
			return;
		}
		$color = is_string( $color ) ? sanitize_hex_color( $color ) : null;
		if ( is_string( $color ) && 7 === strlen( $color ) ) {
			update_term_meta( $id, self::COLOR_META, $color );
		} else {
			delete_term_meta( $id, self::COLOR_META );
		}
	}
}
