<?php
/**
 * Shared helpers for the tests: networks, projects, accounts and entries made through the plugin's own API.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Archive_Api;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Networks;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Workspaces;

/**
 * Base test case.
 */
abstract class Wall_TestCase extends WP_UnitTestCase {

	/**
	 * Counter for unique platform ids.
	 *
	 * @var int
	 */
	private static int $sequence = 0;

	public function set_up(): void {
		parent::set_up();
		// The test library unregisters every meta key after each test.
		if ( ! registered_meta_key_exists( 'post', Entry::META_REMOTE_URL, Post_Type::NAME ) ) {
			Post_Type::register_meta();
		}
	}

	/**
	 * Activates the plugin for the whole network (the tests load it as a must-use plugin, which is neither).
	 *
	 * @return void
	 */
	protected function activate_for_network(): void {
		$file            = plugin_basename( FLAGHOIST_LOG_FILE );
		$active          = get_site_option( 'active_sitewide_plugins', array() );
		$active          = is_array( $active ) ? $active : array();
		$active[ $file ] = time();
		update_site_option( 'active_sitewide_plugins', $active );
	}

	/**
	 * A user with a role on the current site, made a super admin when asked.
	 *
	 * @param string $role  Role.
	 * @param bool   $super Super admin.
	 * @return int User ID.
	 */
	protected function user( string $role, bool $super = false ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		if ( $super ) {
			grant_super_admin( $id );
		}
		return $id;
	}

	/**
	 * A network.
	 *
	 * @param array<string, mixed> $data Fields (default: a Fediverse network keyed `fedi`).
	 * @return int Network id.
	 */
	protected function network( array $data = array() ): int {
		$existing = Networks::get_by_key( (string) ( $data['network_key'] ?? 'fedi' ) );
		if ( $existing ) {
			return $existing['id'];
		}
		$id = Networks::insert(
			array_merge(
				array(
					'network_key'  => 'fedi',
					'label'        => 'Fediverse',
					'publisher'    => 'fediverse',
					'handle_style' => 'fediverse',
				),
				$data
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * A project.
	 *
	 * @param string $name Name.
	 * @return int Project id.
	 */
	protected function workspace( string $name = 'Main project' ): int {
		$existing = get_term_by( 'name', $name, \Flaghoist\Log\Taxonomies::WORKSPACE );
		if ( $existing instanceof WP_Term ) {
			return (int) $existing->term_id;
		}
		$id = Workspaces::insert( array( 'name' => $name ) );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * An account (on a new network and project unless given).
	 *
	 * @param array<string, mixed> $data Fields.
	 * @return int Account id.
	 */
	protected function account( array $data = array() ): int {
		if ( ! isset( $data['network_id'] ) ) {
			$data['network_id'] = $this->network();
		}
		if ( ! isset( $data['workspace_id'] ) ) {
			$data['workspace_id'] = $this->workspace();
		}
		$id = Accounts::insert(
			array_merge(
				array(
					'label'  => 'Me on the Fediverse',
					'handle' => 'me@example.social',
				),
				$data
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * An archived entry through the archive API.
	 *
	 * @param int                  $account_id Account id.
	 * @param array<string, mixed> $item       Item fields (defaults: a logged post with a unique platform id).
	 * @return int Post id.
	 */
	protected function entry( int $account_id, array $item = array() ): int {
		$account = Accounts::get( $account_id );
		$this->assertIsArray( $account );
		++self::$sequence;
		$id = Archive_Api::insert(
			array_merge(
				array(
					'account_id'      => $account_id,
					'network_key'     => $account['network_key'],
					'origin'          => 'logged',
					'content_html'    => '<!-- wp:paragraph --><p>Hello #WordPress number ' . self::$sequence . '</p><!-- /wp:paragraph -->',
					'published_gmt'   => '2024-03-15T10:15:30Z',
					'remote_post_id'  => 'https://example.social/objects/' . self::$sequence,
					'remote_post_url' => 'https://example.social/@me/' . self::$sequence,
				),
				$item
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}
}
