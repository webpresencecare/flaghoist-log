<?php
/**
 * Block `flaghoist-log/wall-year-index` on the site (dynamic: WordPress includes this file for each block).
 *
 * @package Flaghoist\Log
 *
 * @var array<string, mixed> $attributes Block attributes.
 * @var string               $content    Inner blocks, rendered.
 * @var WP_Block             $block      Block instance.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped piece by piece in Blocks::render().
echo Flaghoist\Log\Blocks::render( 'wall-year-index', $attributes, (string) $content, $block );
