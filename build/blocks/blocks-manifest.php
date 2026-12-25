<?php defined( 'ABSPATH' ) || exit;
// This file is generated. Do not modify it manually.
return array(
	'also-posted-to' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/also-posted-to',
		'version' => '0.1.0',
		'title' => 'Timeline: also posted to',
		'category' => 'theme',
		'description' => 'The other networks the same post was also posted to.',
		'keywords' => array(
			'network',
			'cross-post',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'entry-date' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/entry-date',
		'version' => '0.1.0',
		'title' => 'Timeline: date',
		'category' => 'theme',
		'description' => 'The date of a timeline post, linked to the post on its platform or to the entry\'s own page.',
		'keywords' => array(
			'date',
			'time',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'attributes' => array(
			'linkTo' => array(
				'type' => 'string',
				'enum' => array(
					'platform',
					'entry',
					'none'
				),
				'default' => 'platform'
			),
			'format' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'link-card' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/link-card',
		'version' => '0.1.0',
		'title' => 'Timeline: link card',
		'category' => 'theme',
		'description' => 'The preview card (title, description, image) of the link a post shared.',
		'keywords' => array(
			'link',
			'card',
			'preview',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			),
			'align' => array(
				'wide',
				'full'
			),
			'__experimentalBorder' => array(
				'color' => true,
				'radius' => true,
				'style' => true,
				'width' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'media' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/media',
		'version' => '0.1.0',
		'title' => 'Timeline: media',
		'category' => 'theme',
		'description' => 'The images of a timeline post, with the lightbox.',
		'keywords' => array(
			'images',
			'pictures',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			),
			'__experimentalBorder' => array(
				'color' => true,
				'radius' => true,
				'style' => true,
				'width' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'post-meta-line' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/post-meta-line',
		'version' => '0.1.0',
		'title' => 'Timeline: posted on',
		'category' => 'theme',
		'description' => '"Posted on {network}", the date (linked to the original post) and the project.',
		'keywords' => array(
			'date',
			'network',
			'meta',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			),
			'layout' => array(
				'default' => array(
					'type' => 'flex',
					'flexWrap' => 'wrap'
				),
				'allowSwitching' => false,
				'allowInheriting' => false
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'post-text' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/post-text',
		'version' => '0.1.0',
		'title' => 'Timeline: post text',
		'category' => 'theme',
		'description' => 'The text of a timeline post, with mentions and hashtags linked.',
		'keywords' => array(
			'text',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'posted-on' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/posted-on',
		'version' => '0.1.0',
		'title' => 'Timeline: network and account',
		'category' => 'theme',
		'description' => '"Posted on {network} as @handle", with the network\'s icon.',
		'keywords' => array(
			'network',
			'account',
			'handle',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'attributes' => array(
			'showIcon' => array(
				'type' => 'boolean',
				'default' => true
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'quoted-post' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/quoted-post',
		'version' => '0.1.0',
		'title' => 'Timeline: quoted or shared post',
		'category' => 'theme',
		'description' => 'The copy of the post that was quoted or reposted (author, text, pictures, date), shown after the entry\'s own text.',
		'keywords' => array(
			'quote',
			'repost',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			),
			'__experimentalBorder' => array(
				'color' => true,
				'radius' => true,
				'style' => true,
				'width' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'reference' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/reference',
		'version' => '0.1.0',
		'title' => 'Timeline: reply / quote / repost line',
		'category' => 'theme',
		'description' => '"Replying to / Quoting / Reposted from {author}", linking to the original, or the reaction line.',
		'keywords' => array(
			'reply',
			'quote',
			'repost',
			'reaction',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'remote-link' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/remote-link',
		'version' => '0.1.0',
		'title' => 'Timeline: view on the platform',
		'category' => 'theme',
		'description' => 'A link to the live post on its platform.',
		'keywords' => array(
			'link',
			'platform',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'attributes' => array(
			'label' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'thread' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/thread',
		'version' => '0.1.0',
		'title' => 'Timeline: thread',
		'category' => 'theme',
		'description' => 'A "Thread, N posts" label in the feed; the whole thread on the first post\'s own page, each post shown with the blocks inside.',
		'keywords' => array(
			'thread',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			),
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'video' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/video',
		'version' => '0.1.0',
		'title' => 'Timeline: video',
		'category' => 'theme',
		'description' => 'A video entry, embedded from its YouTube/PeerTube address.',
		'keywords' => array(
			'video',
			'youtube',
			'peertube',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'wall-filter' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/wall-filter',
		'version' => '0.1.0',
		'title' => 'Timeline: filter',
		'category' => 'theme',
		'parent' => array(
			'flaghoist-log/wall-filters'
		),
		'description' => 'One control of the timeline\'s filter form: network, project, kind, language, year (and month) or search.',
		'keywords' => array(
			'filter',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'attributes' => array(
			'field' => array(
				'type' => 'string',
				'enum' => array(
					'network',
					'project',
					'kind',
					'language',
					'year',
					'search'
				),
				'default' => 'network'
			),
			'label' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'supports' => array(
			'html' => false,
			'reusable' => false
		),
		'variations' => array(
			array(
				'name' => 'network',
				'title' => 'Network',
				'attributes' => array(
					'field' => 'network'
				),
				'isDefault' => true,
				'isActive' => array(
					'field'
				),
				'scope' => array(
					'inserter',
					'block',
					'transform'
				)
			),
			array(
				'name' => 'project',
				'title' => 'Project',
				'attributes' => array(
					'field' => 'project'
				),
				'isDefault' => false,
				'isActive' => array(
					'field'
				),
				'scope' => array(
					'inserter',
					'block',
					'transform'
				)
			),
			array(
				'name' => 'kind',
				'title' => 'Kind',
				'attributes' => array(
					'field' => 'kind'
				),
				'isDefault' => false,
				'isActive' => array(
					'field'
				),
				'scope' => array(
					'inserter',
					'block',
					'transform'
				)
			),
			array(
				'name' => 'language',
				'title' => 'Language',
				'attributes' => array(
					'field' => 'language'
				),
				'isDefault' => false,
				'isActive' => array(
					'field'
				),
				'scope' => array(
					'inserter',
					'block',
					'transform'
				)
			),
			array(
				'name' => 'year',
				'title' => 'Year',
				'attributes' => array(
					'field' => 'year'
				),
				'isDefault' => false,
				'isActive' => array(
					'field'
				),
				'scope' => array(
					'inserter',
					'block',
					'transform'
				)
			),
			array(
				'name' => 'search',
				'title' => 'Search',
				'attributes' => array(
					'field' => 'search'
				),
				'isDefault' => false,
				'isActive' => array(
					'field'
				),
				'scope' => array(
					'inserter',
					'block',
					'transform'
				)
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'wall-filters' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/wall-filters',
		'version' => '0.1.0',
		'title' => 'Timeline: filters',
		'category' => 'theme',
		'allowedBlocks' => array(
			'flaghoist-log/wall-filter',
			'flaghoist-log/wall-year-index'
		),
		'description' => 'Filter the timeline by network, project, kind, language, year and text, with a year index.',
		'keywords' => array(
			'filter',
			'search',
			'year',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			),
			'__experimentalBorder' => array(
				'color' => true,
				'radius' => true,
				'style' => true,
				'width' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	),
	'wall-year-index' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'flaghoist-log/wall-year-index',
		'version' => '0.1.0',
		'title' => 'Timeline: year index',
		'category' => 'theme',
		'description' => 'The years of the timeline with their number of entries, each linking to that year.',
		'keywords' => array(
			'year',
			'archive',
			'timeline'
		),
		'textdomain' => 'flaghoist-log',
		'supports' => array(
			'html' => false,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true,
				'__experimentalDefaultControls' => array(
					'text' => true
				)
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'textAlign' => true,
				'__experimentalFontFamily' => true,
				'__experimentalFontWeight' => true,
				'__experimentalFontStyle' => true,
				'__experimentalTextTransform' => true,
				'__experimentalLetterSpacing' => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => true
				)
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'style' => 'file:./style-index.css',
		'render' => 'file:./render.php'
	)
);
