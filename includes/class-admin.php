<?php
/**
 * The timeline's admin.
 *
 * - The Flaghoist menu (MENU), shared with the other Flaghoist plugins (each creates it when it is missing): All log
 *   posts (core's posts list, whose "Log a post" button opens the Log a post screen: an entry made in the editor would
 *   have no account, network or origin), then Log settings, one page with tabs: Accounts, Networks, Projects (the
 *   registry), Hashtags and Languages (core's term screens, with the same tabs), Timeline (settings). The screens are React
 *   (src/admin/), reading and saving through Rest.
 * - Network Admin, Settings, Flaghoist Log, when the plugin is activated for the whole network: delete the timeline on
 *   every site on uninstall.
 * - Core's posts list of the timeline, extended with its hooks: columns (network, kind, hashtags, origin, audience),
 *   filters (year instead of the long month list, network, kind, audience) and the private entries review (bulk
 *   actions "Make public" and "Keep private (reviewed)", Audience).
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Query;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu entries, screens, scripts and the posts list.
 */
final class Admin {

	/** The Flaghoist menu, shared by the Flaghoist plugins (same slug and title in each). */
	public const MENU = 'flaghoist';

	/** The menu's icon: a signal hoist (a halyard with two flags), in the icon registry (every Flaghoist plugin ships it). */
	public const ICON = 'flaghoist/flag';

	/** The posts list. */
	public const PARENT = 'edit.php?post_type=' . Post_Type::NAME;

	/** Page slugs. */
	public const PAGE_LOG      = 'flaghoist-log-log-post';
	public const PAGE_SETTINGS = 'flaghoist-log-settings';
	public const PAGE_NETWORK  = 'flaghoist-log';

	/** Log settings' tabs that are this plugin's screens: tab => React screen. */
	private const TAB_SCREENS = array(
		'accounts' => 'registry',
		'networks' => 'registry',
		'projects' => 'registry',
		'timeline' => 'settings',
	);

	/** Log settings' tabs that are core's term screens: tab => taxonomy. */
	private const TAB_TAXONOMIES = array(
		'hashtags'  => Taxonomies::HASHTAG,
		'languages' => Taxonomies::LANGUAGE,
	);

	/** The posts list's audience filter (query argument and column key). */
	public const AUDIENCE_ARG = 'flaghoist_log_audience';

	/** Bulk actions. */
	public const ACTION_PUBLIC  = 'flaghoist_log_make_public';
	public const ACTION_PRIVATE = 'flaghoist_log_keep_private';

	/** What a bulk action did, in the address of the list it returns to. */
	private const RESULT_ARGS = array( 'flaghoist_log_made_public', 'flaghoist_log_kept_private', 'flaghoist_log_unchanged' );

	/**
	 * Hook suffixes of the pages added, and the screen each one shows.
	 *
	 * @var array<string, string>
	 */
	private static array $hooks = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_icon' ) );
		add_action( 'admin_menu', array( __CLASS__, 'flaghoist_menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'site_menu' ) );
		add_action( 'admin_menu', array( __CLASS__, 'settings_menu' ), 20 );
		add_action( 'admin_menu', array( __CLASS__, 'tidy_menu' ), 999 );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		add_action( 'all_admin_notices', array( __CLASS__, 'term_screen_tabs' ) );
		add_filter( 'views_edit-' . Post_Type::NAME, array( __CLASS__, 'views' ) );
		add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FLAGHOIST_LOG_FILE ), array( __CLASS__, 'site_action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( FLAGHOIST_LOG_FILE ), array( __CLASS__, 'network_action_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'load-post-new.php', array( __CLASS__, 'redirect_new' ) );

		add_filter( 'manage_' . Post_Type::NAME . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . Post_Type::NAME . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'disable_months_dropdown', array( __CLASS__, 'disable_months' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'filters' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_query' ) );
		add_filter( 'bulk_actions-edit-' . Post_Type::NAME, array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . Post_Type::NAME, array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
	}

	// Menus and screens.

	/**
	 * The Flaghoist menu, when no other Flaghoist plugin made it yet (priority 9: before anyone adds to it). Its entries
	 * come from each plugin, in the order of their priorities: All log posts (core, 10), Import (11), Outbound's
	 * screens (12), Log settings (20), Outbound settings (21).
	 *
	 * @return void
	 */
	public static function flaghoist_menu(): void {
		if ( empty( $GLOBALS['admin_page_hooks'][ self::MENU ] ) ) {
			// The family's name is not translated.
			add_menu_page( 'Flaghoist', 'Flaghoist', 'edit_posts', self::MENU, '__return_empty_string', self::ICON, 26 );
		}
	}

	/**
	 * The Flaghoist icon (a private collection: the menu uses it, the editor's icon picker does not list it), unless
	 * another Flaghoist plugin registered it first.
	 *
	 * @return void
	 */
	public static function register_icon(): void {
		if ( ! \WP_Icon_Collections_Registry::get_instance()->is_registered( 'flaghoist' ) ) {
			wp_register_icon_collection(
				'flaghoist',
				array(
					'label'  => 'Flaghoist',
					'public' => false,
				)
			);
		}
		if ( ! \WP_Icons_Registry::get_instance()->is_registered( self::ICON ) ) {
			wp_register_icon(
				self::ICON,
				array(
					'label'     => __( 'Signal flags on a halyard', 'flaghoist-log' ),
					'file_path' => FLAGHOIST_LOG_DIR . '/assets/icons/flag.svg',
				)
			);
		}
	}

	/**
	 * Log a post: a page without a menu entry (WordPress's way: no parent), opened by the list's "Log a post" button.
	 *
	 * @return void
	 */
	public static function site_menu(): void {
		self::add( '', __( 'Log a post', 'flaghoist-log' ), __( 'Log a post', 'flaghoist-log' ), 'manage_options', self::PAGE_LOG, 'log-post' );
	}

	/**
	 * Log settings, after the other Flaghoist plugins' daily screens.
	 *
	 * @return void
	 */
	public static function settings_menu(): void {
		self::add( self::MENU, __( 'Log settings', 'flaghoist-log' ), __( 'Log settings', 'flaghoist-log' ), 'manage_options', self::PAGE_SETTINGS, 'log-settings' );
	}

	/**
	 * The menu without the entry WordPress adds by itself (the menu's own page, first).
	 *
	 * @return void
	 */
	public static function tidy_menu(): void {
		remove_submenu_page( self::MENU, self::MENU );
	}

	/**
	 * The Flaghoist menu stays open on Log a post and on the hashtag and language screens.
	 *
	 * @param mixed $parent_file Parent menu.
	 * @return string
	 */
	public static function parent_file( $parent_file ): string {
		return self::own_screen() ? self::MENU : (string) $parent_file;
	}

	/**
	 * The entry shown as current: All log posts on Log a post, Log settings on the term screens.
	 *
	 * @param mixed $submenu_file Current entry.
	 * @return string
	 */
	public static function submenu_file( $submenu_file ): string {
		$screen = self::own_screen();
		if ( 'log' === $screen ) {
			return self::PARENT;
		}
		return 'terms' === $screen ? self::PAGE_SETTINGS : (string) ( $submenu_file ?? '' );
	}

	/**
	 * Which of the screens needing help with the menu is shown: 'log' (Log a post), 'terms' (hashtags, languages), ''.
	 *
	 * @return string
	 */
	private static function own_screen(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return '';
		}
		if ( in_array( $screen->base, array( 'edit-tags', 'term' ), true ) && in_array( $screen->taxonomy, self::TAB_TAXONOMIES, true ) ) {
			return 'terms';
		}
		return str_ends_with( $screen->id, '_page_' . self::PAGE_LOG ) ? 'log' : '';
	}

	/**
	 * Log settings' tabs.
	 *
	 * @return array<string, string> Tab => label.
	 */
	public static function tabs(): array {
		return array(
			'accounts'  => __( 'Accounts', 'flaghoist-log' ),
			'networks'  => __( 'Networks', 'flaghoist-log' ),
			'projects'  => __( 'Projects', 'flaghoist-log' ),
			'hashtags'  => __( 'Hashtags', 'flaghoist-log' ),
			'languages' => __( 'Languages', 'flaghoist-log' ),
			'timeline'  => __( 'Timeline', 'flaghoist-log' ),
		);
	}

	/**
	 * A Log settings tab's address.
	 *
	 * @param string $tab Tab (accounts, networks, projects, hashtags, languages, timeline).
	 * @return string
	 */
	public static function settings_url( string $tab = 'accounts' ): string {
		if ( isset( self::TAB_TAXONOMIES[ $tab ] ) ) {
			return admin_url( 'edit-tags.php?taxonomy=' . self::TAB_TAXONOMIES[ $tab ] . '&post_type=' . Post_Type::NAME );
		}
		$tab = isset( self::TAB_SCREENS[ $tab ] ) ? $tab : 'accounts';
		return admin_url( 'admin.php?page=' . self::PAGE_SETTINGS . '&tab=' . $tab );
	}

	/**
	 * The Log settings tab asked for in the address (the first one when none or unknown).
	 *
	 * @return string
	 */
	private static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show.
		return isset( self::TAB_SCREENS[ $tab ] ) ? $tab : 'accounts';
	}

	/**
	 * Log settings' tab bar (core's nav tabs, as on Settings, Privacy): links, the current one marked.
	 *
	 * @param string $current Current tab.
	 * @return void
	 */
	private static function render_tabs( string $current ): void {
		echo '<nav class="nav-tab-wrapper flaghoist-log-nav" aria-label="' . esc_attr__( 'Log settings', 'flaghoist-log' ) . '">';
		foreach ( self::tabs() as $tab => $label ) {
			$is = $tab === $current;
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::settings_url( $tab ) ),
				$is ? ' nav-tab-active' : '',
				$is ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * The same tab bar above core's hashtag and language screens (they are Log settings' tabs).
	 *
	 * @return void
	 */
	public static function term_screen_tabs(): void {
		if ( 'terms' !== self::own_screen() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen  = get_current_screen();
		$current = (string) array_search( $screen ? $screen->taxonomy : '', self::TAB_TAXONOMIES, true );
		echo '<div class="wrap flaghoist-log-term-tabs">';
		self::render_tabs( $current );
		echo '</div>';
	}

	/**
	 * A "To review" view on the posts list: private entries whose audience is unknown (the review's filter).
	 *
	 * @param mixed $views Views.
	 * @return array<string, string>
	 */
	public static function views( $views ): array {
		$views = (array) $views;
		$count = Audience::counts()['to_review'];
		if ( ! $count ) {
			return $views;
		}
		$current                          = isset( $_GET[ self::AUDIENCE_ARG ] ) && Audience::TO_REVIEW === sanitize_text_field( wp_unslash( $_GET[ self::AUDIENCE_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which view is shown.
		$views['flaghoist_log_to_review'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( add_query_arg( self::AUDIENCE_ARG, Audience::TO_REVIEW, admin_url( self::PARENT ) ) ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'To review', 'flaghoist-log' ),
			esc_html( number_format_i18n( $count ) )
		);
		return $views;
	}

	/**
	 * Network Admin, Settings, Flaghoist Log, when the plugin is activated for the whole network.
	 *
	 * @return void
	 */
	public static function network_menu(): void {
		if ( Settings::network_wide() ) {
			// The plugin's name is not translated (only the words after " - " in its Plugin Name header are).
			self::add( 'settings.php', 'Flaghoist Log', 'Flaghoist Log', 'manage_network_options', self::PAGE_NETWORK, 'network-settings' );
		}
	}

	/**
	 * Adds one page.
	 *
	 * @param string $parent_menu Parent menu.
	 * @param string $title       Page title.
	 * @param string $menu_title  Menu title.
	 * @param string $capability  Capability.
	 * @param string $slug        Page slug.
	 * @param string $screen      Screen name (registry, settings, log-post, network-settings).
	 * @phpstan-param non-falsy-string $slug
	 * @return void
	 */
	private static function add( string $parent_menu, string $title, string $menu_title, string $capability, string $slug, string $screen ): void {
		$hook = add_submenu_page( $parent_menu, $title, $menu_title, $capability, $slug, array( __CLASS__, 'render' ) );
		if ( ! is_string( $hook ) ) {
			return;
		}
		self::$hooks[ $hook ] = $screen;
		if ( '' === $parent_menu ) {
			// A page without a menu entry has no title for WordPress to find: give it its own (the heading, the tab's title).
			add_action(
				'load-' . $hook,
				static function () use ( $title ): void {
					$GLOBALS['title'] = $title; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core reads the page title from this global.
				}
			);
		}
	}

	/**
	 * A screen's address.
	 *
	 * @param string $page Page slug (one of the PAGE_ constants).
	 * @return string
	 */
	public static function url( string $page ): string {
		if ( self::PAGE_NETWORK === $page ) {
			return network_admin_url( 'settings.php?page=' . self::PAGE_NETWORK );
		}
		return admin_url( 'admin.php?page=' . $page );
	}

	/**
	 * A Settings link on the site's Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function site_action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::settings_url( 'timeline' ) ), esc_html__( 'Settings', 'flaghoist-log' ) ) );
		}
		return $links;
	}

	/**
	 * A Settings link on the network's Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function network_action_links( $links ): array {
		$links = (array) $links;
		if ( Settings::network_wide() && current_user_can( 'manage_network_options' ) ) {
			array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url( self::PAGE_NETWORK ) ), esc_html__( 'Settings', 'flaghoist-log' ) ) );
		}
		return $links;
	}

	/**
	 * A screen: its heading and the root its React screen fills. Called through the page's own hook, which is its
	 * hook suffix.
	 *
	 * @return void
	 */
	public static function render(): void {
		$screen = self::$hooks[ current_filter() ] ?? '';
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		if ( 'log-settings' === $screen ) {
			$tab = self::current_tab();
			self::render_tabs( $tab );
			$screen = self::TAB_SCREENS[ $tab ];
		}
		printf(
			'<div id="%1$s" class="flaghoist-log-admin"><noscript><p>%2$s</p></noscript></div></div>',
			esc_attr( 'flaghoist-log-' . $screen ),
			esc_html__( 'This screen needs JavaScript.', 'flaghoist-log' )
		);
	}

	/**
	 * Core's "Add New" address of the timeline opens Log a post (or the list, for someone who cannot log posts).
	 *
	 * @return void
	 */
	public static function redirect_new(): void {
		global $typenow;
		if ( Post_Type::NAME !== $typenow ) {
			return;
		}
		wp_safe_redirect( current_user_can( 'manage_options' ) ? self::url( self::PAGE_LOG ) : admin_url( self::PARENT ) );
		exit;
	}

	// Scripts.

	/**
	 * Loads a screen's script and styles on its page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		$screen = self::$hooks[ (string) $hook_suffix ] ?? '';
		if ( '' === $screen ) {
			return;
		}
		if ( 'log-settings' === $screen ) {
			$screen = self::TAB_SCREENS[ self::current_tab() ];
		}
		$entry  = 'network-settings' === $screen ? 'settings' : $screen;
		$handle = 'flaghoist-log-' . $entry;
		$asset  = self::asset( $entry );
		if ( 'settings' !== $entry ) {
			// Core's media window, for the network icon and the pictures of a logged post (@wordpress/media-utils).
			wp_enqueue_media();
		}
		wp_enqueue_script( $handle, plugins_url( 'build/admin/' . $entry . '.js', FLAGHOIST_LOG_FILE ), $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'flaghoist-log', FLAGHOIST_LOG_DIR . '/languages' );
		wp_add_inline_script( $handle, 'window.flaghoistLogAdmin = ' . wp_json_encode( self::config( $screen ) ) . ';', 'before' );
		if ( is_readable( FLAGHOIST_LOG_DIR . '/build/admin/' . $entry . '.css' ) ) {
			wp_enqueue_style( $handle, plugins_url( 'build/admin/' . $entry . '.css', FLAGHOIST_LOG_FILE ), array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}

	/**
	 * What a screen needs to start: the registries' choices and the screens' addresses. Never a secret.
	 *
	 * @param string $screen Screen name.
	 * @return array<string, mixed>
	 */
	public static function config( string $screen ): array {
		$config = array( 'screen' => $screen );
		if ( 'settings' === $screen ) {
			$config['kinds']        = self::options( Taxonomies::get_kinds() );
			$config['homeUrl']      = trailingslashit( home_url() );
			$config['defaultBases'] = Settings::default_bases();
		} elseif ( 'registry' === $screen ) {
			$config['protocols']     = self::options( Networks::protocol_labels() );
			$config['handleStyles']  = self::options( self::handle_style_labels() );
			$config['contentStyles'] = self::content_style_options();
			// Log settings' tab bar chooses the list: the screen shows that one, without tabs of its own.
			$config['tab'] = self::current_tab();
		} elseif ( 'log-post' === $screen ) {
			$config['accounts']    = Entry_Editor::account_options();
			$config['kinds']       = self::options( Taxonomies::get_kinds() );
			$config['reactions']   = self::reaction_options();
			$config['timezone']    = wp_timezone_string();
			$config['registryUrl'] = self::settings_url( 'accounts' );
		}
		return $config;
	}

	/**
	 * Labels of the handle styles.
	 *
	 * @return array<string, string>
	 */
	public static function handle_style_labels(): array {
		return array(
			'simple'    => __( 'Simple (one placeholder in a profile address)', 'flaghoist-log' ),
			'fediverse' => __( 'Fediverse (user@server)', 'flaghoist-log' ),
			'free_url'  => __( 'Free address (the full profile link)', 'flaghoist-log' ),
		);
	}

	/**
	 * A slug → label map as a list of {value, label}.
	 *
	 * @param array<string, string> $labels Labels.
	 * @return list<array{value: string, label: string}>
	 */
	public static function options( array $labels ): array {
		$out = array();
		foreach ( $labels as $value => $label ) {
			$out[] = array(
				'value' => (string) $value,
				'label' => $label,
			);
		}
		return $out;
	}

	/**
	 * The reactions as {value, label} (with their emoji).
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public static function reaction_options(): array {
		$out = array();
		foreach ( Reactions::all() as $slug => $reaction ) {
			$out[] = array(
				'value' => $slug,
				'label' => trim( $reaction['emoji'] . ' ' . $reaction['label'] ),
			);
		}
		return $out;
	}

	/**
	 * The content styles as {value, label, description}.
	 *
	 * @return list<array{value: string, label: string, description: string}>
	 */
	public static function content_style_options(): array {
		$out = array();
		foreach ( Content_Styles::all() as $key => $style ) {
			$out[] = array(
				'value'       => (string) $key,
				'label'       => (string) $style['label'],
				'description' => (string) $style['description'],
			);
		}
		return $out;
	}

	/**
	 * Dependencies and version of a built admin script (build/admin/<name>.asset.php).
	 *
	 * @param string $name Entry name.
	 * @return array{dependencies: array<int, non-falsy-string>, version: string}
	 */
	public static function asset( string $name ): array {
		$file  = FLAGHOIST_LOG_DIR . '/build/admin/' . $name . '.asset.php';
		$asset = is_readable( $file ) ? require $file : array();
		return array(
			'dependencies' => is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_filter( array_map( 'strval', $asset['dependencies'] ) ) ) : array(),
			'version'      => is_array( $asset ) && isset( $asset['version'] ) ? (string) $asset['version'] : FLAGHOIST_LOG_VERSION,
		);
	}

	// The posts list.

	/**
	 * Whether the current screen is the timeline's posts list.
	 *
	 * @return bool
	 */
	private static function on_list(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'edit-' . Post_Type::NAME === $screen->id;
	}

	/**
	 * Columns: where the entry was posted, its kind, hashtags, origin and audience, before the date.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ): array {
		$ours = array(
			'flaghoist_log_network'  => __( 'Network', 'flaghoist-log' ),
			'flaghoist_log_kind'     => __( 'Kind', 'flaghoist-log' ),
			'flaghoist_log_hashtags' => __( 'Hashtags', 'flaghoist-log' ),
			'flaghoist_log_origin'   => __( 'Origin', 'flaghoist-log' ),
			self::AUDIENCE_ARG       => __( 'Audience', 'flaghoist-log' ),
		);
		$new  = array();
		$done = false;
		foreach ( (array) $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$new  = array_merge( $new, $ours );
				$done = true;
			}
			$new[ (string) $key ] = (string) $label;
		}
		return $done ? $new : array_merge( $new, $ours );
	}

	/**
	 * One cell of the posts list.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post id.
	 * @return void
	 */
	public static function column( $column, $post_id ): void {
		$post_id    = (int) $post_id;
		$taxonomies = array(
			'flaghoist_log_network'  => Taxonomies::NETWORK,
			'flaghoist_log_kind'     => Taxonomies::KIND,
			'flaghoist_log_hashtags' => Taxonomies::HASHTAG,
		);
		if ( isset( $taxonomies[ $column ] ) ) {
			$terms = get_the_terms( $post_id, $taxonomies[ $column ] );
			$names = is_array( $terms ) ? array_map( static fn( WP_Term $term ): string => $term->name, $terms ) : array();
			echo $names ? esc_html( implode( ', ', $names ) ) : '&#8212;';
			return;
		}
		if ( 'flaghoist_log_origin' === $column ) {
			echo esc_html( Entry::origin_label( Entry::origin( $post_id ) ) );
			return;
		}
		if ( self::AUDIENCE_ARG === $column ) {
			$note = (string) get_post_meta( $post_id, Entry::META_AUDIENCE, true );
			if ( '' === $note ) {
				echo '&#8212;';
				return;
			}
			echo esc_html( $note );
			if ( '' !== (string) get_post_meta( $post_id, Entry::META_AUDIENCE_REVIEWED, true ) ) {
				echo '<br><span class="description">' . esc_html__( 'Reviewed: kept private', 'flaghoist-log' ) . '</span>';
			}
		}
	}

	/**
	 * The month list is replaced by a year list on the timeline.
	 *
	 * @param bool   $disable   Whether to hide it.
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function disable_months( $disable, $post_type ): bool {
		return Post_Type::NAME === $post_type ? true : (bool) $disable;
	}

	/**
	 * Filters above the list: year, network, kind, audience.
	 *
	 * @param string $post_type Post type.
	 * @param string $which     `top` or `bottom`.
	 * @return void
	 */
	public static function filters( $post_type, $which = 'top' ): void {
		if ( Post_Type::NAME !== $post_type || 'top' !== $which ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$year     = isset( $_GET['m'] ) ? absint( wp_unslash( $_GET['m'] ) ) : 0;
		$audience = isset( $_GET[ self::AUDIENCE_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::AUDIENCE_ARG ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<label for="flaghoist-log-filter-year" class="screen-reader-text">' . esc_html__( 'Filter by year', 'flaghoist-log' ) . '</label>';
		echo '<select name="m" id="flaghoist-log-filter-year"><option value="0">' . esc_html__( 'All years', 'flaghoist-log' ) . '</option>';
		foreach ( Audience::years() as $option ) {
			printf( '<option value="%1$d"%2$s>%1$d</option>', (int) $option, selected( $year, $option, false ) );
		}
		echo '</select>';

		foreach ( array( Taxonomies::NETWORK, Taxonomies::KIND ) as $taxonomy ) {
			self::taxonomy_filter( $taxonomy );
		}

		$counts = Audience::counts();
		if ( ! $counts['values'] ) {
			return;
		}
		echo '<label for="flaghoist-log-filter-audience" class="screen-reader-text">' . esc_html__( 'Filter by audience', 'flaghoist-log' ) . '</label>';
		echo '<select name="' . esc_attr( self::AUDIENCE_ARG ) . '" id="flaghoist-log-filter-audience"><option value="">' . esc_html__( 'All audiences', 'flaghoist-log' ) . '</option>';
		if ( $counts['to_review'] ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( Audience::TO_REVIEW ),
				selected( $audience, Audience::TO_REVIEW, false ),
				/* translators: %s: number of entries. */
				esc_html( sprintf( __( 'Unknown, to review (%s)', 'flaghoist-log' ), number_format_i18n( $counts['to_review'] ) ) )
			);
		}
		foreach ( $counts['values'] as $value => $count ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $audience, $value, false ),
				/* translators: 1: audience note (for example "Friends"), 2: number of entries. */
				esc_html( sprintf( _x( '%1$s (%2$s)', 'audience and number of entries', 'flaghoist-log' ), $value, number_format_i18n( $count ) ) )
			);
		}
		echo '</select>';
	}

	/**
	 * One taxonomy's filter (its query variable is the taxonomy's name).
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	private static function taxonomy_filter( string $taxonomy ): void {
		$object = get_taxonomy( $taxonomy );
		$terms  = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
		if ( ! $object || ! is_array( $terms ) || ! $terms ) {
			return;
		}
		$current = isset( $_GET[ $taxonomy ] ) ? sanitize_title( wp_unslash( $_GET[ $taxonomy ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$id      = 'flaghoist-log-filter-' . $taxonomy;
		/* translators: %s: taxonomy name (Network, Kind). */
		echo '<label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html( sprintf( __( 'Filter by %s', 'flaghoist-log' ), $object->labels->singular_name ) ) . '</label>';
		echo '<select name="' . esc_attr( $taxonomy ) . '" id="' . esc_attr( $id ) . '">';
		/* translators: %s: taxonomy name, plural (Networks, Kinds). */
		echo '<option value="">' . esc_html( sprintf( __( 'All: %s', 'flaghoist-log' ), $object->labels->name ) ) . '</option>';
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $term->slug ), selected( $current, $term->slug, false ), esc_html( $term->name ) );
			}
		}
		echo '</select>';
	}

	/**
	 * Applies the audience filter to the list's query.
	 *
	 * @param WP_Query $query Query.
	 * @return void
	 */
	public static function filter_query( $query ): void {
		if ( ! $query instanceof WP_Query || ! is_admin() || ! $query->is_main_query() || Post_Type::NAME !== $query->get( 'post_type' ) || ! self::on_list() ) {
			return;
		}
		$audience = isset( $_GET[ self::AUDIENCE_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::AUDIENCE_ARG ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		if ( '' === $audience ) {
			return;
		}
		$clauses = Audience::meta_query_for( $audience );
		$current = $query->get( 'meta_query' );
		if ( is_array( $current ) && $current ) {
			$clauses = array(
				'relation' => 'AND',
				$current,
				$clauses,
			);
		}
		$query->set( 'meta_query', $clauses ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin list filter over one meta key.
	}

	/**
	 * The review's bulk actions.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 * @return array<string, string>
	 */
	public static function bulk_actions( $actions ): array {
		$actions                         = (array) $actions;
		$actions[ self::ACTION_PUBLIC ]  = __( 'Make public', 'flaghoist-log' );
		$actions[ self::ACTION_PRIVATE ] = __( 'Keep private (reviewed)', 'flaghoist-log' );
		return $actions;
	}

	/**
	 * Runs a review bulk action (core has checked the list's nonce); each entry is checked against the user's rights.
	 *
	 * @param string     $redirect Where to go back to.
	 * @param string     $action   Action.
	 * @param array<int> $ids      Selected entries.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ): string {
		$redirect = (string) $redirect;
		if ( ! in_array( $action, array( self::ACTION_PUBLIC, self::ACTION_PRIVATE ), true ) ) {
			return $redirect;
		}
		$ids     = array_map( 'intval', (array) $ids );
		$allowed = array_values( array_filter( $ids, static fn( int $id ): bool => current_user_can( 'edit_post', $id ) ) );
		$changed = self::ACTION_PUBLIC === $action ? Audience::make_public( $allowed ) : Audience::keep_private( $allowed );
		$key     = self::ACTION_PUBLIC === $action ? 'flaghoist_log_made_public' : 'flaghoist_log_kept_private';
		return add_query_arg(
			array(
				$key                      => count( $changed ),
				'flaghoist_log_unchanged' => count( $ids ) - count( $changed ),
			),
			remove_query_arg( self::RESULT_ARGS, $redirect )
		);
	}

	/**
	 * The counts in the address are dropped once shown (a reload does not repeat the notice).
	 *
	 * @param array<int, string> $args Query arguments.
	 * @return array<int, string>
	 */
	public static function removable_args( $args ): array {
		return array_merge( (array) $args, self::RESULT_ARGS );
	}

	/**
	 * Says what a review bulk action did.
	 *
	 * @return void
	 */
	public static function bulk_notice(): void {
		if ( ! self::on_list() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display of counts only.
		$public    = isset( $_GET['flaghoist_log_made_public'] ) ? absint( $_GET['flaghoist_log_made_public'] ) : null;
		$private   = isset( $_GET['flaghoist_log_kept_private'] ) ? absint( $_GET['flaghoist_log_kept_private'] ) : null;
		$unchanged = isset( $_GET['flaghoist_log_unchanged'] ) ? absint( $_GET['flaghoist_log_unchanged'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null === $public && null === $private ) {
			return;
		}
		if ( null !== $public ) {
			/* translators: %s: number of entries. */
			$message = sprintf( _n( '%s entry made public.', '%s entries made public.', $public, 'flaghoist-log' ), number_format_i18n( $public ) );
		} else {
			$private = (int) $private;
			/* translators: %s: number of entries. */
			$message = sprintf( _n( '%s entry kept private and marked as reviewed.', '%s entries kept private and marked as reviewed.', $private, 'flaghoist-log' ), number_format_i18n( $private ) );
		}
		if ( $unchanged ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of entries. */
				_n( '%s was left as it was (not private, or nothing to review).', '%s were left as they were (not private, or nothing to review).', $unchanged, 'flaghoist-log' ),
				number_format_i18n( $unchanged )
			);
		}
		wp_admin_notice(
			esc_html( $message ),
			array(
				'type'        => 'success',
				'dismissible' => true,
			)
		);
	}
}
