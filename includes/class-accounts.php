<?php
/**
 * Accounts: the site owner's own accounts on a network ("@alex@mastodon.example"). Each is a term of the private account
 * taxonomy, assigned to its entries; its network, project, handle and profile address are term meta. A retired account
 * keeps its entries but is no longer offered for new ones.
 *
 * An account may hold connection details for reading (a server address and an access token, for posts only a logged-in
 * reader can fetch). They are kept encrypted (Secrets), never in plain text, meta, REST answers or logs.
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
 * Reads and writes accounts.
 *
 * @phpstan-type Account array{id: int, label: string, network_id: int, workspace_id: int, handle: string, profile_url: string, retired: bool, network_key: string, network_label: string}
 */
final class Accounts {

	/** Term meta keys, by field. */
	private const META = array(
		'network_id'   => '_flaghoist_log_network',
		'workspace_id' => '_flaghoist_log_workspace',
		'handle'       => '_flaghoist_log_handle',
		'profile_url'  => '_flaghoist_log_profile_url',
		'retired'      => '_flaghoist_log_retired',
	);

	/** Connection fields an account may hold (all strings). */
	public const CONNECTION_FIELDS = array( 'server', 'access_token', 'identifier', 'app_password' );

	/**
	 * Accounts, by network then label.
	 *
	 * @param array{network_id?: int, workspace_id?: int, include_retired?: bool} $args Filters (retired ones included unless include_retired is false).
	 * @return list<Account>
	 */
	public static function get_all( array $args = array() ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomies::ACCOUNT,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		$all   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof WP_Term ) {
				continue;
			}
			$account = self::from_term( $term );
			if ( isset( $args['network_id'] ) && $account['network_id'] !== (int) $args['network_id'] ) {
				continue;
			}
			if ( isset( $args['workspace_id'] ) && $account['workspace_id'] !== (int) $args['workspace_id'] ) {
				continue;
			}
			if ( isset( $args['include_retired'] ) && ! $args['include_retired'] && $account['retired'] ) {
				continue;
			}
			$all[] = $account;
		}
		usort( $all, static fn( array $a, array $b ): int => array( $a['network_label'], $a['label'] ) <=> array( $b['network_label'], $b['label'] ) );
		return $all;
	}

	/**
	 * An account by id (term id).
	 *
	 * @param int $id Account id.
	 * @return Account|null
	 */
	public static function get( int $id ): ?array {
		$term = $id > 0 ? get_term( $id, Taxonomies::ACCOUNT ) : null;
		return $term instanceof WP_Term ? self::from_term( $term ) : null;
	}

	/**
	 * An account's fields from its term.
	 *
	 * @param WP_Term $term Term.
	 * @return Account
	 */
	public static function from_term( WP_Term $term ): array {
		$meta    = static fn( string $field ): string => (string) get_term_meta( $term->term_id, self::META[ $field ], true );
		$network = Networks::get( (int) $meta( 'network_id' ) );
		return array(
			'id'            => (int) $term->term_id,
			'label'         => $term->name,
			'network_id'    => (int) $meta( 'network_id' ),
			'workspace_id'  => (int) $meta( 'workspace_id' ),
			'handle'        => $meta( 'handle' ),
			'profile_url'   => $meta( 'profile_url' ),
			'retired'       => '1' === $meta( 'retired' ),
			'network_key'   => $network ? $network['network_key'] : '',
			'network_label' => $network ? $network['label'] : '',
		);
	}

	/**
	 * Creates an account.
	 *
	 * @param array<string, mixed> $data `label` and `network_id` required; `workspace_id`, `handle`, `profile_url`, `retired`.
	 * @return int|WP_Error New account id.
	 */
	public static function insert( array $data ) {
		$clean = self::sanitize( $data );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$network = Networks::get( $clean['network_id'] );
		$base    = sanitize_title( ( $network ? $network['network_key'] : 'account' ) . '-' . ( '' !== $clean['handle'] ? $clean['handle'] : $clean['label'] ) );
		$slug    = wp_unique_term_slug( '' !== $base ? $base : 'account', (object) array( 'taxonomy' => Taxonomies::ACCOUNT ) );
		$term    = wp_insert_term( $clean['label'], Taxonomies::ACCOUNT, array( 'slug' => $slug ) );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		self::write_meta( (int) $term['term_id'], $clean );
		/**
		 * Fires after an account was created or changed.
		 *
		 * @param int                  $id   Account id.
		 * @param array<string, mixed> $data The fields given.
		 */
		do_action( 'flaghoist_log_account_saved', (int) $term['term_id'], $data );
		return (int) $term['term_id'];
	}

	/**
	 * Changes an account: only the fields given. Moving it to another network or project moves its entries too.
	 *
	 * @param int                  $id   Account id.
	 * @param array<string, mixed> $data Fields.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ) {
		$existing = self::get( $id );
		if ( ! $existing ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'That account does not exist.', 'flaghoist-log' ) );
		}
		$clean = self::sanitize( array_merge( $existing, $data ) );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		if ( $clean['label'] !== $existing['label'] ) {
			$result = wp_update_term( $id, Taxonomies::ACCOUNT, array( 'name' => $clean['label'] ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		self::write_meta( $id, $clean );
		if ( $clean['network_id'] !== $existing['network_id'] || $clean['workspace_id'] !== $existing['workspace_id'] ) {
			self::move_entries( $id );
			if ( $clean['network_id'] !== $existing['network_id'] ) {
				Remote_Ids::rebuild();
			}
		}
		/** This action is documented in includes/class-accounts.php */
		do_action( 'flaghoist_log_account_saved', $id, $data );
		return true;
	}

	/**
	 * Gives an account's entries its network and project again, in chunks with term counting deferred (thousands of
	 * entries). If a request is cut off half way, `wp flaghoist-log reindex` repairs the rest.
	 *
	 * @param int $id Account id.
	 * @return void
	 */
	private static function move_entries( int $id ): void {
		Archive_Api::begin_batch();
		foreach ( array_chunk( self::entry_ids( $id ), 500 ) as $chunk ) {
			_prime_post_caches( $chunk, true, true );
			foreach ( $chunk as $post_id ) {
				Taxonomies::assign_from_account( $post_id );
			}
			wp_cache_flush_runtime();
		}
		Archive_Api::end_batch();
	}

	/**
	 * Retires an account (keeps its entries; not offered for new ones), or brings it back.
	 *
	 * @param int  $id      Account id.
	 * @param bool $retired Retired.
	 * @return true|WP_Error
	 */
	public static function set_retired( int $id, bool $retired ) {
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'That account does not exist.', 'flaghoist-log' ) );
		}
		if ( $retired ) {
			/**
			 * Filters whether an account may be retired (a publisher refuses while it has unsent posts).
			 *
			 * @param true|WP_Error $allowed True, or the reason.
			 * @param int           $id      Account id.
			 */
			$allowed = apply_filters( 'flaghoist_log_can_retire_account', true, $id );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}
		update_term_meta( $id, self::META['retired'], $retired ? '1' : '0' );
		return true;
	}

	/**
	 * Deletes an account that has no entries, with its connection details.
	 *
	 * @param int $id Account id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'That account does not exist.', 'flaghoist-log' ) );
		}
		$entries = count( self::entry_ids( $id ) );
		if ( $entries > 0 ) {
			return new WP_Error(
				'flaghoist_log_account_in_use',
				sprintf(
					/* translators: %d: number of log posts. */
					_n( 'This account still has %d log post. Retire it instead, or delete the log post first.', 'This account still has %d log posts. Retire it instead, or delete the log posts first.', $entries, 'flaghoist-log' ),
					$entries
				)
			);
		}
		$result = wp_delete_term( $id, Taxonomies::ACCOUNT );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Ids of an account's entries, whatever their status.
	 *
	 * @param int $id Account id.
	 * @return list<int>
	 */
	public static function entry_ids( int $id ): array {
		$ids = get_objects_in_term( $id, Taxonomies::ACCOUNT );
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * Cleans an account's fields.
	 *
	 * @param array<string, mixed> $data Fields.
	 * @return array{label: string, network_id: int, workspace_id: int, handle: string, profile_url: string, retired: bool}|WP_Error
	 */
	private static function sanitize( array $data ) {
		$label        = trim( sanitize_text_field( (string) ( $data['label'] ?? '' ) ) );
		$network_id   = (int) ( $data['network_id'] ?? 0 );
		$workspace_id = (int) ( $data['workspace_id'] ?? 0 );
		if ( '' === $label ) {
			return new WP_Error( 'flaghoist_log_invalid_account', __( 'An account needs a label.', 'flaghoist-log' ) );
		}
		if ( ! Networks::get( $network_id ) ) {
			return new WP_Error( 'flaghoist_log_no_network', __( 'Choose an existing network for the account.', 'flaghoist-log' ) );
		}
		if ( $workspace_id > 0 && ! Workspaces::get( $workspace_id ) ) {
			return new WP_Error( 'flaghoist_log_no_workspace', __( 'That project does not exist.', 'flaghoist-log' ) );
		}
		return array(
			'label'        => $label,
			'network_id'   => $network_id,
			'workspace_id' => max( 0, $workspace_id ),
			'handle'       => self::sanitize_handle( $data['handle'] ?? '' ),
			'profile_url'  => mb_substr( Urls::clean( $data['profile_url'] ?? '' ), 0, 255 ),
			'retired'      => ! empty( $data['retired'] ),
		);
	}

	/**
	 * Writes the fields' term meta.
	 *
	 * @param int                  $id    Term id.
	 * @param array<string, mixed> $clean Clean fields.
	 * @return void
	 */
	private static function write_meta( int $id, array $clean ): void {
		update_term_meta( $id, self::META['network_id'], (string) $clean['network_id'] );
		update_term_meta( $id, self::META['workspace_id'], (string) $clean['workspace_id'] );
		update_term_meta( $id, self::META['handle'], $clean['handle'] );
		update_term_meta( $id, self::META['profile_url'], $clean['profile_url'] );
		update_term_meta( $id, self::META['retired'], $clean['retired'] ? '1' : '0' );
	}

	/**
	 * A handle without its leading @.
	 *
	 * @param mixed $handle Handle.
	 * @return string
	 */
	public static function sanitize_handle( $handle ): string {
		return ltrim( sanitize_text_field( is_string( $handle ) ? $handle : '' ), '@' );
	}

	/**
	 * The account's profile address: the one saved, else built from the handle and the network.
	 *
	 * @param array<string, mixed>      $account Account.
	 * @param array<string, mixed>|null $network Its network, when already at hand.
	 * @return string
	 */
	public static function profile_url_for( array $account, ?array $network = null ): string {
		if ( ! empty( $account['profile_url'] ) ) {
			return Urls::clean( $account['profile_url'] );
		}
		$handle = self::sanitize_handle( $account['handle'] ?? '' );
		if ( '' === $handle ) {
			return '';
		}
		$network = $network ?? Networks::get( (int) ( $account['network_id'] ?? 0 ) );
		if ( ! $network ) {
			return '';
		}
		if ( 'fediverse' === $network['publisher'] || 'fediverse' === $network['handle_style'] ) {
			return preg_match( '/^([^@\s\/]+)@([^@\s\/]+\.[^@\s\/]+)$/', $handle, $m ) ? Urls::clean( 'https://' . $m[2] . '/@' . $m[1] ) : '';
		}
		if ( 'simple' === $network['handle_style'] && '' !== $network['url_template'] ) {
			return Urls::clean( str_replace( '{handle}', rawurlencode( $handle ), $network['url_template'] ) );
		}
		return '';
	}

	/**
	 * How the account is shown: `@handle` when it has a simple handle, else its label.
	 *
	 * @param array<string, mixed> $account Account.
	 * @return string
	 */
	public static function display_name( array $account ): string {
		$handle = self::sanitize_handle( $account['handle'] ?? '' );
		if ( '' !== $handle && ! preg_match( '/[\s\/]/', $handle ) ) {
			return '@' . $handle;
		}
		return (string) ( $account['label'] ?? '' );
	}

	// Connection details (Secrets: encrypted options, never autoloaded).

	/**
	 * The secret's name for an account (Secrets::option() gives its option).
	 *
	 * @param int $id Account id.
	 * @return string
	 */
	public static function secret_name( int $id ): string {
		return 'account-' . $id;
	}

	/**
	 * Whether an account has connection details saved.
	 *
	 * @param int $id Account id.
	 * @return bool
	 */
	public static function has_connection( int $id ): bool {
		return array() !== self::connection( $id );
	}

	/**
	 * An account's connection details (empty when none, or when they no longer decrypt: the site's salts changed).
	 *
	 * @param int $id Account id.
	 * @return array<string, string>
	 */
	public static function connection( int $id ): array {
		$value = Secrets::get( self::secret_name( $id ) );
		$data  = '' !== $value ? json_decode( $value, true ) : null;
		$out   = array();
		foreach ( self::CONNECTION_FIELDS as $field ) {
			if ( is_array( $data ) && isset( $data[ $field ] ) && is_string( $data[ $field ] ) && '' !== $data[ $field ] ) {
				$out[ $field ] = $data[ $field ];
			}
		}
		return $out;
	}

	/**
	 * Saves connection details: fields given replace the saved ones, empty strings remove them; nothing left deletes
	 * the secret.
	 *
	 * @param int                  $id     Account id.
	 * @param array<string, mixed> $fields Connection fields.
	 * @return true|WP_Error
	 */
	public static function set_connection( int $id, array $fields ) {
		$merged = self::connection( $id );
		foreach ( self::CONNECTION_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $fields ) ) {
				continue;
			}
			$value = trim( is_string( $fields[ $field ] ) ? $fields[ $field ] : '' );
			if ( '' === $value ) {
				unset( $merged[ $field ] );
			} elseif ( 'server' === $field ) {
					// Typed as "fedi.example": https is added; requests with a token only ever go over https.
					$server = Urls::normalize( esc_url_raw( $value, array( 'https' ) ) );
				if ( '' === $server ) {
					return new WP_Error( 'flaghoist_log_invalid_server', __( 'The server address must be an https address, for example https://mastodon.example.', 'flaghoist-log' ) );
				}
					$merged[ $field ] = $server;
			} else {
				$merged[ $field ] = sanitize_text_field( $value );
			}
		}
		$merged = array_filter( $merged, static fn( $value ): bool => '' !== $value );
		if ( ! $merged ) {
			self::delete_connection( $id );
			return true;
		}
		if ( ! Secrets::set( self::secret_name( $id ), (string) wp_json_encode( $merged ) ) ) {
			return new WP_Error( 'flaghoist_log_connection_not_saved', __( 'The connection details could not be saved. Please try again.', 'flaghoist-log' ) );
		}
		return true;
	}

	/**
	 * Hooks: an account term deleted any way (the screen, WP-CLI, another plugin) takes its connection details along.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'delete_' . Taxonomies::ACCOUNT, array( __CLASS__, 'delete_connection' ) );
	}

	/**
	 * Deletes an account's connection details.
	 *
	 * @param int|string $id Account id.
	 * @return void
	 */
	public static function delete_connection( $id ): void {
		Secrets::delete( self::secret_name( (int) $id ) );
	}
}
