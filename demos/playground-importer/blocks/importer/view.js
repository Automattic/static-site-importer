/* global FileReader */

( function () {
	const roots = document.querySelectorAll( '[data-static-site-importer]' );

	// The hosted Playground client owns long-running PHP requests. Its service
	// worker navigation transport has a shorter fixed reply window.
	const requestImport = async function ( url, options ) {
		let playground;
		try {
			playground = window.top.playground;
		} catch {
			// An embedded or exported site may have a different-origin parent.
		}
		if ( playground && typeof playground.request === 'function' ) {
			const site = new URL( await playground.absoluteUrl );
			const target = new URL( url, window.location.href );
			const sitePath = site.pathname.replace( /\/$/, '' ) + '/';
			if ( target.origin === site.origin && target.pathname.startsWith( sitePath ) ) {
				const response = await playground.request( {
					url: target.href,
					method: options.method,
					headers: options.headers,
					body: new TextEncoder().encode( options.body ),
				} );
				return new Response( response.bytes, { status: response.httpStatusCode } );
			}
		}
		return fetch( url, options );
	};

	const fileToBase64 = function ( file ) {
		return new Promise( function ( resolve, reject ) {
			const reader = new FileReader();
			reader.onload = function () {
				const result = typeof reader.result === 'string' ? reader.result : '';
				resolve( result.replace( /^data:[^,]*,/, '' ) );
			};
			reader.onerror = function () {
				reject( reader.error || new Error( 'Unable to read uploaded file.' ) );
			};
			reader.readAsDataURL( file );
		} );
	};

	const fileToText = function ( file ) {
		return typeof file.text === 'function' ? file.text() : new Promise( function ( resolve, reject ) {
			const reader = new FileReader();
			reader.onload = function () {
				resolve( typeof reader.result === 'string' ? reader.result : '' );
			};
			reader.onerror = function () {
				reject( reader.error || new Error( 'Unable to read uploaded file.' ) );
			};
			reader.readAsText( file );
		} );
	};

	const uploadedFilePath = function ( file ) {
		return file.webkitRelativePath || file.name || 'upload';
	};

	const shouldIncludeSiteFile = function ( path ) {
		const normalized = String( path || '' ).replace( /\\/g, '/' ).replace( /^\/+/, '' );
		const parts = normalized.split( '/' ).filter( Boolean );
		const name = parts.length ? parts[ parts.length - 1 ] : '';

		if ( name === '.DS_Store' ) {
			return false;
		}

		return ! ( name.toLowerCase() === 'result.json' && ! parts.includes( 'assets' ) );
	};

	const droppedFilesByRoot = new WeakMap();

	const selectedInputFiles = function ( inputs, root ) {
		const inputFiles = Array.prototype.slice.call( inputs || [] ).flatMap( function ( input ) {
			return input && input.files ? Array.prototype.slice.call( input.files ).map( function ( file ) {
				return { file, path: uploadedFilePath( file ) };
			} ) : [];
		} );
		const droppedFiles = root ? droppedFilesByRoot.get( root ) || [] : [];
		return inputFiles.concat( droppedFiles );
	};

	const readDirectoryEntries = function ( reader ) {
		return new Promise( function ( resolve, reject ) {
			const entries = [];
			const readBatch = function () {
				reader.readEntries( function ( batch ) {
					if ( ! batch.length ) {
						resolve( entries );
						return;
					}
					entries.push.apply( entries, batch );
					readBatch();
				}, reject );
			};
			readBatch();
		} );
	};

	const fileFromEntry = function ( entry ) {
		return new Promise( function ( resolve, reject ) {
			entry.file( resolve, reject );
		} );
	};

	const filesFromEntry = async function ( entry ) {
		if ( entry.isFile ) {
			const file = await fileFromEntry( entry );
			return [ { file, path: ( entry.fullPath || file.name || 'upload' ).replace( /^\//, '' ) } ];
		}

		if ( entry.isDirectory ) {
			const entries = await readDirectoryEntries( entry.createReader() );
			const nested = await Promise.all( entries.map( filesFromEntry ) );
			return nested.flat();
		}

		return [];
	};

	const droppedFiles = async function ( dataTransfer ) {
		const items = Array.prototype.slice.call( dataTransfer && dataTransfer.items ? dataTransfer.items : [] );
		const entries = items.map( function ( item ) {
			return typeof item.webkitGetAsEntry === 'function' ? item.webkitGetAsEntry() : null;
		} ).filter( Boolean );

		if ( entries.length ) {
			const nested = await Promise.all( entries.map( filesFromEntry ) );
			return nested.flat();
		}

		return Array.prototype.slice.call( dataTransfer && dataTransfer.files ? dataTransfer.files : [] ).map( function ( file ) {
			return { file, path: uploadedFilePath( file ) };
		} );
	};

	const setDroppedFiles = function ( root, files ) {
		droppedFilesByRoot.set( root, files );
		const dropzone = root.querySelector( '[data-static-site-importer-dropzone]' );
		if ( dropzone ) {
			if ( files.length ) {
				dropzone.setAttribute( 'data-static-site-importer-dropped-count', String( files.length ) );
			} else {
				dropzone.removeAttribute( 'data-static-site-importer-dropped-count' );
			}
		}
	};

	const buildFiles = async function ( inputs, root ) {
		const selectedFiles = selectedInputFiles( inputs, root );
		const files = selectedFiles.filter( function ( record ) {
			const path = record.path || uploadedFilePath( record.file );
			return ! /\.zip$/i.test( record.file.name || path || '' ) && shouldIncludeSiteFile( path );
		} );
		return Promise.all( files.map( async function ( upload ) {
			const file = upload.file;
			const path = upload.path || uploadedFilePath( file );
			const output = {
				path,
				name: file.name || path,
				type: file.type || '',
				size: file.size || 0,
			};

			if ( /\.html?$/i.test( path ) || /^text\//i.test( file.type || '' ) ) {
				output.content = await fileToText( file );
			} else {
				output.content_base64 = await fileToBase64( file );
			}

			return output;
		} ) );
	};

	const buildArchive = async function ( inputs, root ) {
		const selectedFiles = selectedInputFiles( inputs, root );
		const archive = selectedFiles.find( function ( upload ) {
			return /\.zip$/i.test( upload.file.name || upload.path || '' );
		} );
		if ( ! archive ) {
			return null;
		}
		const file = archive.file;

		return {
			path: archive.path || file.name || 'website.zip',
			name: file.name || 'website.zip',
			type: file.type || 'application/zip',
			size: file.size || 0,
			content_base64: await fileToBase64( file ),
		};
	};

	const setReport = function ( root, report ) {
		const status = root.querySelector( '[data-static-site-importer-status]' );
		const reportEl = root.querySelector( '[data-static-site-importer-report]' );
		if ( status ) {
			status.hidden = false;
		}
		if ( reportEl ) {
			reportEl.hidden = false;
			reportEl.value = JSON.stringify( report, null, 2 );
		}
	};

	const showStatus = function ( root, message ) {
		const status = root.querySelector( '[data-static-site-importer-status]' );
		const progress = root.querySelector( '[data-static-site-importer-progress]' );
		if ( status && progress ) {
			status.hidden = false;
		}
		if ( progress ) {
			progress.hidden = false;
			progress.textContent = message;
		}
	};

	// What a tester should know about the result, in words that fit Playground.
	const resultNotes = function ( report ) {
		const summary = ( report.result && report.result.import_report_summary ) || {};
		const notes = ( summary.diagnostics || [] ).flatMap( function ( finding ) {
			switch ( finding.code ) {
				case 'static_site_importer_original_html_forms_connected':
					return [ 'You can send the form on this site. WordPress keeps the message under Jetpack → Forms, but Playground does not send email, so nobody gets it by mail.' ];
				case 'static_site_importer_original_html_forms_not_connected':
					return [ 'Sending forms does not work in this Playground. ' + finding.message ];
				case 'static_site_importer_original_html_unavailable':
					return [ finding.message ];
			}
			// A point the import leaves to someone to decide.
			return finding.advice ? [ finding.message + ' ' + finding.advice ] : [];
		} );
		return Array.from( new Set( notes ) );
	};

	// The importer never replaces another design's page, and a tester can just start over.
	const failureMessage = function ( error ) {
		return error.code === 'static_site_importer_original_html_address_taken'
			? 'A design you imported before has a page at the same address. Open the link you came from in a new tab for an empty WordPress, and import this design there.'
			: error.message || 'Import request failed.';
	};

	const showResult = function ( root, report ) {
		const result = root.querySelector( '[data-static-site-importer-result]' );
		const notes = root.querySelector( '[data-static-site-importer-notes]' );
		const pages = report.result && report.result.page_count;
		showStatus( root, 'Your site is ready.' + ( pages ? ' Pages imported: ' + pages + '.' : '' ) );
		if ( notes ) {
			notes.replaceChildren( ...resultNotes( report ).map( function ( note ) {
				const item = document.createElement( 'li' );
				item.textContent = note;
				return item;
			} ) );
		}
		if ( result ) {
			result.hidden = false;
			result.scrollIntoView( { block: 'center' } );
		}
	};

	const hideResult = function ( root ) {
		root.querySelectorAll( '[data-static-site-importer-result], [data-static-site-importer-report]' ).forEach( function ( element ) {
			element.hidden = true;
		} );
	};

	const keepsHtml = function ( root ) {
		const choice = root.querySelector( '[data-static-site-importer-conversion]:checked' );
		return Boolean( choice && choice.value === 'original_html' );
	};

	const sampleArchive = async function ( root ) {
		const sample = root.querySelector( '[data-static-site-importer-sample]:checked' );
		if ( ! sample ) {
			return null;
		}
		const name = sample.value + '.zip';
		const response = await fetch( root.getAttribute( 'data-static-site-importer-samples-url' ) + name );
		if ( ! response.ok ) {
			throw new Error( 'The sample design could not be loaded.' );
		}
		const file = await response.blob();
		return { path: name, name, type: 'application/zip', size: file.size, content_base64: await fileToBase64( file ) };
	};

	// One source at a time: choosing one puts the others back.
	const bindSources = function ( root ) {
		const samples = root.querySelectorAll( '[data-static-site-importer-sample]' );
		const uploads = root.querySelectorAll( '[data-static-site-importer-source-files], [data-static-site-importer-source-directory]' );
		const typed = root.querySelectorAll( '[data-static-site-importer-source-url], [data-static-site-importer-source-html]' );
		const selected = root.querySelector( '[data-static-site-importer-selected]' );
		const url = root.querySelector( '[data-static-site-importer-source-url]' );
		const figma = root.querySelector( '[data-static-site-importer-upload-figma]' );
		const notice = root.querySelector( '[data-static-site-importer-kept-notice]' );

		const showSelected = function () {
			const names = selectedInputFiles( uploads, root ).map( function ( upload ) {
				return upload.path;
			} );
			if ( selected ) {
				selected.hidden = ! names.length;
				selected.textContent = names.length > 1 ? names.length + ' files chosen: ' + names.slice( 0, 3 ).join( ', ' ) + ( names.length > 3 ? ', …' : '' ) : 'Chosen: ' + names.join();
			}
		};
		const clear = function ( inputs ) {
			inputs.forEach( function ( input ) {
				input.value = '';
			} );
		};
		const clearSamples = function () {
			samples.forEach( function ( sample ) {
				sample.checked = false;
			} );
		};

		samples.forEach( function ( sample ) {
			sample.addEventListener( 'change', function () {
				clear( uploads );
				clear( typed );
				setDroppedFiles( root, [] );
				showSelected();
			} );
		} );
		uploads.forEach( function ( input ) {
			input.addEventListener( 'change', function () {
				clearSamples();
				setDroppedFiles( root, [] );
				showSelected();
			} );
		} );
		typed.forEach( function ( input ) {
			input.addEventListener( 'input', clearSamples );
		} );
		const dropzone = root.querySelector( '[data-static-site-importer-dropzone]' );
		if ( dropzone ) {
			dropzone.addEventListener( 'drop', async function ( event ) {
				event.preventDefault();
				const files = await droppedFiles( event.dataTransfer );
				if ( ! files.length ) {
					return;
				}
				clear( uploads );
				clearSamples();
				setDroppedFiles( root, files );
				showSelected();
			} );
		}

		const showConversion = function () {
			const kept = keepsHtml( root );
			if ( notice ) {
				notice.hidden = ! kept;
			}
			if ( url ) {
				url.disabled = kept;
			}
			if ( figma ) {
				figma.disabled = kept || root.getAttribute( 'data-static-site-importer-figma-available' ) !== '1';
			}
		};
		root.querySelectorAll( '[data-static-site-importer-conversion]' ).forEach( function ( choice ) {
			choice.addEventListener( 'change', showConversion );
		} );
		showConversion();
	};

	const hasSource = function ( source ) {
		return Boolean(
			( source.files && source.files.length > 0 ) ||
			( source.archive && source.archive.content_base64 ) ||
			( source.html && source.html.trim() ) ||
			( source.url && source.url.trim() )
		);
	};

	const bindDropzone = function ( root ) {
		const dropzone = root.querySelector( '[data-static-site-importer-dropzone]' );
		if ( ! dropzone ) {
			return;
		}

		[ 'dragenter', 'dragover' ].forEach( function ( eventName ) {
			dropzone.addEventListener( eventName, function ( event ) {
				event.preventDefault();
				dropzone.classList.add( 'ssi-importer__dropzone--dragging' );
			} );
		} );

		[ 'dragleave', 'drop' ].forEach( function ( eventName ) {
			dropzone.addEventListener( eventName, function () {
				dropzone.classList.remove( 'ssi-importer__dropzone--dragging' );
			} );
		} );
	};

	const clickInput = function ( root, triggerSelector, inputSelector ) {
		const trigger = root.querySelector( triggerSelector );
		const input = root.querySelector( inputSelector );
		if ( ! trigger || ! input ) {
			return;
		}

		trigger.addEventListener( 'click', function () {
			input.click();
		} );
	};

	const bindUploadTriggers = function ( root ) {
		clickInput( root, '[data-static-site-importer-upload-files]', '[data-static-site-importer-source-files]' );
		clickInput( root, '[data-static-site-importer-upload-folder]', '[data-static-site-importer-source-directory]' );
		clickInput( root, '[data-static-site-importer-upload-figma]', '[data-static-site-importer-source-figma-file]' );
	};

	const submitFigmaFile = async function ( root, file ) {
		if ( root.getAttribute( 'data-static-site-importer-figma-available' ) !== '1' ) {
			showStatus( root, 'Figma import requires zstd support in this runtime.' );
			return;
		}

		const restUrl = root.getAttribute( 'data-static-site-importer-figma-rest-url' );
		const nonce = root.getAttribute( 'data-static-site-importer-nonce' );
		const formData = new FormData();
		formData.append( 'figma_file', file );
		formData.append( 'apply_to_current_site', '1' );
		formData.append( 'activate', '1' );
		formData.append( 'theme_materialization', 'block' );

		hideResult( root );
		showStatus( root, 'Preparing Figma file for WordPress preview...' );

		try {
			const response = await fetch( restUrl, {
				method: 'POST',
				headers: {
					'X-WP-Nonce': nonce,
				},
				body: formData,
			} );
			const report = await response.json();
			setReport( root, report );
			if ( response.ok && report.success ) {
				showResult( root, report );
			} else {
				showStatus( root, response.ok ? 'Figma import request complete.' : 'Figma import request failed.' );
			}
		} catch ( error ) {
			setReport( root, { success: false, error: { message: error.message } } );
			showStatus( root, 'Figma import request failed.' );
		}
	};

	roots.forEach( function ( root ) {
		bindDropzone( root );
		bindUploadTriggers( root );
		bindSources( root );

		const figmaInput = root.querySelector( '[data-static-site-importer-source-figma-file]' );
		if ( figmaInput ) {
			figmaInput.addEventListener( 'change', function () {
				const file = figmaInput.files && figmaInput.files.length ? figmaInput.files[ 0 ] : null;
				if ( file ) {
					submitFigmaFile( root, file );
				}
			} );
		}

		const submit = root.querySelector( '[data-static-site-importer-submit]' );
		if ( ! submit ) {
			return;
		}

		submit.addEventListener( 'click', async function () {
			if ( submit.disabled ) {
				return;
			}
			// Disable before reading the upload: building the archive is async,
			// and a button that stays enabled meanwhile accepts a second submit
			// and reports "idle" to anything waiting for the request to settle.
			submit.disabled = true;
			try {
				await runImport();
			} finally {
				submit.disabled = false;
			}
		} );

		const runImport = async function () {
			const sourceUrl = root.querySelector( '[data-static-site-importer-source-url]' );
			const html = root.querySelector( '[data-static-site-importer-source-html]' );
			const uploadInputs = root.querySelectorAll( '[data-static-site-importer-source-files], [data-static-site-importer-source-directory]' );
			hideResult( root );
			let source;
			try {
				source = {
					url: sourceUrl && ! sourceUrl.disabled ? sourceUrl.value : '',
					html: html ? html.value : '',
					files: await buildFiles( uploadInputs, root ),
					archive: await sampleArchive( root ) || await buildArchive( uploadInputs, root ),
				};
			} catch ( error ) {
				setReport( root, { success: false, error: { message: error.message } } );
				showStatus( root, error.message );
				return;
			}

			if ( ! hasSource( source ) ) {
				const chooseSource = keepsHtml( root ) ? 'Upload a website, or paste HTML to start.' : 'Enter a public URL, upload a website, or paste HTML to start.';
				setReport( root, { success: false, error: { message: chooseSource } } );
				showStatus( root, chooseSource );
				return;
			}

			const isUrlOnly = Boolean( source.url.trim() && ! source.html.trim() && ! source.files.length && ! source.archive );
			showStatus( root, 'Importing. This can take a minute, longer if the design has a form...' );

			try {
				const restUrl = root.getAttribute( 'data-static-site-importer-rest-url' );
				const nonce = root.getAttribute( 'data-static-site-importer-nonce' );
				const postImport = async function ( importSource, importId, lifecycle ) {
					const body = {
						source: importSource,
						apply_to_current_site: true,
						activate: true,
						// The site is disposable, and trying a design both ways is the point.
						overwrite: true,
						theme_materialization: 'block',
					};
					if ( keepsHtml( root ) ) {
						body.conversion = 'original_html';
					}
					if ( importId ) {
						body.source = Object.assign( {}, importSource, { import_id: importId } );
					}
					if ( lifecycle && lifecycle.runtime_lifecycle_checkpoint ) {
						body.runtime_lifecycle_phase = 'resume';
						body.runtime_lifecycle_checkpoint = lifecycle.runtime_lifecycle_checkpoint;
						body.runtime_lifecycle_request_id = lifecycle.fresh_runtime ? lifecycle.fresh_runtime.request_id : '';
					}
					return requestImport( restUrl, {
						method: 'POST',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': nonce,
						},
						body: JSON.stringify( body ),
					} );
				};

				let response = await postImport( source, '' );
				let report = await response.json();

				if ( response.ok && report.continuation === true ) {
					const maxContinuations = 64;
					let steps = 0;
					let lifecycle = null;
					while ( response.ok && report.continuation === true && ! report.error && steps < maxContinuations ) {
						steps++;
						const nextImportId = report.import_id || '';
						const nextSource = isUrlOnly ? { url: report.url || source.url } : { type: 'files' };
						if ( report.result && report.result.runtime_lifecycle_checkpoint ) {
							lifecycle = report.result;
						}
						showStatus( root, 'Continuing WordPress preview (' + steps + ')...' );
						response = await postImport( nextSource, nextImportId, lifecycle );
						report = await response.json();
					}
				}
				if ( response.ok && report.continuation === true && ! report.error ) {
					report = Object.assign( {}, report, {
						success: false,
						error: {
							code: 'static_site_importer_continuation_limit_reached',
							message: 'Import did not reach terminal completion after 64 continuation requests.',
						},
					} );
				}

				setReport( root, report );

				if ( ! response.ok || report.error ) {
					showStatus( root, failureMessage( report.error || {} ) );
				} else if ( report.success ) {
					showResult( root, report );
				} else {
					showStatus( root, 'Preview request failed.' );
				}
			} catch ( error ) {
				setReport( root, { success: false, error: { message: error.message } } );
				showStatus( root, 'Preview request failed.' );
			}
		};
	} );
} )();
