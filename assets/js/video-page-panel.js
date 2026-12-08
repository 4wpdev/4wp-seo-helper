/* global wp, forwpSeoVideoPage */

( function ( wp, cfg ) {
	if ( ! cfg ) {
		return;
	}

	const el = wp.element.createElement;
	const { registerPlugin } = wp.plugins;
	const PluginDocumentSettingPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	const { SelectControl } = wp.components;
	const { useSelect, useDispatch } = wp.data;
	const { __ } = wp.i18n;

	const flatten = ( blocks ) =>
		blocks.reduce( ( all, b ) => all.concat( [ b ], flatten( b.innerBlocks || [] ) ), [] );

	const Panel = () => {
		const state = useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			const meta = editor.getEditedPostAttribute( 'meta' ) || {};
			const names = flatten( select( 'core/block-editor' ).getBlocks() ).map( ( b ) => b.name );
			const series = editor.getEditedPostAttribute( cfg.seriesRestKey );
			const excerpt = editor.getEditedPostAttribute( 'excerpt' ) || '';
			const content = editor.getEditedPostContent() || '';

			return {
				meta,
				title: ( editor.getEditedPostAttribute( 'title' ) || '' ).trim(),
				description: excerpt.trim() !== '' || content.replace( /<[^>]+>/g, '' ).trim() !== '',
				thumbnail: !! editor.getEditedPostAttribute( 'featured_media' ),
				series: Array.isArray( series ) && series.length > 0,
				faq: names.some( ( n ) => n.indexOf( 'forwp/faq' ) === 0 ),
				outcomes: names.includes( 'forwp-seo/video-outcomes' ),
				references: names.includes( 'forwp-seo/video-references' ),
				code: names.includes( 'core/code' ),
			};
		}, [] );

		const { editPost } = useDispatch( 'core/editor' );
		const level = state.meta[ cfg.levelMeta ] || '';
		const course = state.meta[ cfg.courseMeta ] || '';
		const courseOptions = [ { value: '', label: __( '— none —', '4wp-seo-helper' ) } ].concat(
			Object.keys( cfg.courses || {} ).map( ( value ) => ( { value, label: cfg.courses[ value ] } ) )
		);

		const rows = [
			[ state.title, __( 'Title', '4wp-seo-helper' ), true ],
			[ state.description, __( 'Description', '4wp-seo-helper' ), true ],
			[ state.thumbnail, __( 'Thumbnail (featured image) — needed for VideoObject', '4wp-seo-helper' ), true ],
			[ !! ( state.meta.video_file_id || state.meta.youtube_id ), __( 'Video file or YouTube id', '4wp-seo-helper' ), true ],
			[ !! ( state.meta.transcript || '' ).trim(), __( 'Transcript (from captions)', '4wp-seo-helper' ), true ],
			[ Number( state.meta.duration ) > 0, __( 'Duration', '4wp-seo-helper' ), true ],
			[ state.series, __( 'Video series', '4wp-seo-helper' ), false ],
			[ state.faq, __( 'Key Takeaways: 2–3 questions (4WP FAQ)', '4wp-seo-helper' ), false ],
			[ level !== '', __( 'Level', '4wp-seo-helper' ), false ],
			[ course !== '', __( 'Course (LMS section)', '4wp-seo-helper' ), false ],
			[ state.outcomes, __( 'Learning outcomes block', '4wp-seo-helper' ), false ],
			[ state.references, __( 'References block', '4wp-seo-helper' ), false ],
			[ state.code, __( 'Code example (if needed)', '4wp-seo-helper' ), false ],
		];

		const options = [ { value: '', label: __( '— not set —', '4wp-seo-helper' ) } ].concat(
			Object.keys( cfg.levels ).map( ( value ) => ( { value, label: cfg.levels[ value ] } ) )
		);

		return el(
			PluginDocumentSettingPanel,
			{ name: 'forwp-seo-video-page', title: __( 'Video page (SEO)', '4wp-seo-helper' ) },
			el( SelectControl, {
				label: __( 'Level', '4wp-seo-helper' ),
				value: level,
				options,
				onChange: ( value ) => editPost( { meta: { [ cfg.levelMeta ]: value } } ),
				__nextHasNoMarginBottom: true,
			} ),
			el( SelectControl, {
				label: __( 'Course', '4wp-seo-helper' ),
				value: course,
				options: courseOptions,
				onChange: ( value ) => editPost( { meta: { [ cfg.courseMeta ]: value } } ),
				__nextHasNoMarginBottom: true,
			} ),
			el(
				'ul',
				{ style: { margin: '12px 0 0', paddingLeft: 0, listStyle: 'none' } },
				rows.map( ( [ ok, label, required ], i ) =>
					el(
						'li',
						{ key: i, style: { margin: '0 0 4px' } },
						( ok ? '✅ ' : required ? '⚠️ ' : '○ ' ) + label + ( required ? '' : ' ' + __( '(optional)', '4wp-seo-helper' ) )
					)
				)
			)
		);
	};

	if ( PluginDocumentSettingPanel ) {
		registerPlugin( 'forwp-seo-video-page', { render: Panel } );
	}
} )( window.wp, window.forwpSeoVideoPage );
