/* global wp */

( function ( wp ) {
	const el = wp.element.createElement;
	const { registerBlockType } = wp.blocks;
	const { __ } = wp.i18n;
	const { useBlockProps, InnerBlocks, InspectorControls } = wp.blockEditor;
	const { PanelBody, TextControl } = wp.components;
	const ServerSideRender = wp.serverSideRender;

	const CATEGORY = 'forwp-seo-video';

	if ( wp.blocks.getCategories && ! wp.blocks.getCategories().some( ( c ) => c.slug === CATEGORY ) ) {
		wp.blocks.setCategories( [
			...wp.blocks.getCategories(),
			{ slug: CATEGORY, title: __( 'Video page', '4wp-seo-helper' ) },
		] );
	}

	function registerWrapper( name, title, className, icon, description, template ) {
		registerBlockType( name, {
			apiVersion: 3,
			title,
			icon,
			category: CATEGORY,
			description,
			supports: { html: false, className: true },
			edit: () =>
				el(
					'section',
					useBlockProps( { className } ),
					el( InnerBlocks, { templateLock: false, template } )
				),
			save: () => el( InnerBlocks.Content ),
		} );
	}

	registerWrapper(
		'forwp-seo/video-outcomes',
		__( 'Video Learning outcomes', '4wp-seo-helper' ),
		'forwp-seo-video-outcomes',
		'welcome-learn-more',
		__( 'What the viewer can do after the video. List items become Schema.org "teaches".', '4wp-seo-helper' ),
		[
			[ 'core/heading', { level: 2, content: __( 'Learning outcomes', '4wp-seo-helper' ) } ],
			[ 'core/list' ],
		]
	);

	registerWrapper(
		'forwp-seo/video-references',
		__( 'Video References', '4wp-seo-helper' ),
		'forwp-seo-video-references',
		'admin-links',
		__( 'Documentation, GitHub, API. Links become Schema.org "citation".', '4wp-seo-helper' ),
		[
			[ 'core/heading', { level: 2, content: __( 'References', '4wp-seo-helper' ) } ],
			[ 'core/list' ],
		]
	);

	registerBlockType( 'forwp-seo/video-transcript', {
		apiVersion: 3,
		title: __( 'Video transcript', '4wp-seo-helper' ),
		icon: 'media-text',
		category: CATEGORY,
		description: __( 'Collapsed transcript from the video captions (4WP Social).', '4wp-seo-helper' ),
		usesContext: [ 'postId', 'postType' ],
		attributes: {
			heading: { type: 'string', default: 'Video transcript' },
			summary: { type: 'string', default: 'Show the full transcript' },
		},
		supports: { html: false, className: true },
		edit: ( { attributes, setAttributes, context } ) =>
			el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Text', '4wp-seo-helper' ) },
						el( TextControl, {
							label: __( 'Heading', '4wp-seo-helper' ),
							value: attributes.heading,
							onChange: ( v ) => setAttributes( { heading: v } ),
						} ),
						el( TextControl, {
							label: __( 'Toggle text', '4wp-seo-helper' ),
							value: attributes.summary,
							onChange: ( v ) => setAttributes( { summary: v } ),
						} )
					)
				),
				el( ServerSideRender, {
					block: 'forwp-seo/video-transcript',
					attributes,
					urlQueryArgs: context && context.postId ? { post_id: context.postId } : {},
					EmptyResponsePlaceholder: () =>
						el( 'p', { className: 'forwp-seo-video-placeholder' }, __( 'Video transcript — shows when the video has captions.', '4wp-seo-helper' ) ),
				} )
			),
		save: () => null,
	} );

	registerBlockType( 'forwp-seo/video-meta', {
		apiVersion: 3,
		title: __( 'Video meta', '4wp-seo-helper' ),
		icon: 'clock',
		category: CATEGORY,
		description: __( 'Published date · duration · level.', '4wp-seo-helper' ),
		usesContext: [ 'postId', 'postType' ],
		supports: { html: false, className: true },
		edit: () =>
			el(
				'p',
				useBlockProps( { className: 'forwp-seo-video-meta' } ),
				__( 'Date · Duration · Level', '4wp-seo-helper' )
			),
		save: () => null,
	} );
} )( window.wp );
