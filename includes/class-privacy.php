<?php
/**
 * Privacy: the suggested text for the site's privacy policy (Settings, Privacy). The timeline keeps no data about its
 * visitors: no cookies, no accounts, no forms.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Suggests the privacy policy text.
 */
final class Privacy {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'policy_content' ) );
	}

	/**
	 * The suggested text.
	 *
	 * @return string HTML.
	 */
	public static function text(): string {
		$paragraphs = array(
			__( 'This site keeps a public archive of the posts its owner published on social networks. An entry can include a copy of another person’s post that the owner answered, quoted, reposted or reacted to: that person’s name, handle and profile address, the text, the pictures and the date, as they were public on the network. The names and handles of people mentioned in the owner’s posts appear as they did on the network.', 'flaghoist-log' ),
			__( 'Posts the owner did not share publicly on the network are kept as private entries, visible only to the site’s administrators. If you appear in an entry and want it removed or changed, contact us.', 'flaghoist-log' ),
			__( 'Some entries show a video from another site (such as YouTube or PeerTube). When you view such an entry, your browser loads the video player from that site, which can see your IP address and set its own cookies. The timeline itself sets no cookies and needs no account.', 'flaghoist-log' ),
		);
		return implode( '', array_map( static fn( string $text ): string => '<p>' . esc_html( $text ) . '</p>', $paragraphs ) );
	}

	/**
	 * Adds the text to core's privacy policy guide.
	 *
	 * @return void
	 */
	public static function policy_content(): void {
		wp_add_privacy_policy_content( 'Flaghoist Log', wp_kses_post( self::text() ) );
	}
}
