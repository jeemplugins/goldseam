/**
 * Goldseam admin screens: Issues and Code Health.
 *
 * Plain JavaScript, no build step. All text from the server is inserted with
 * text nodes (never innerHTML), so theme code and file names cannot inject markup.
 */
( function () {
	'use strict';

	const apiFetch = window.wp.apiFetch;
	const { __, _n, sprintf } = window.wp.i18n;
	const root = document.getElementById( 'goldseam-app' );
	if ( ! root ) {
		return;
	}

	const SEVERITIES = [ 'critical', 'high', 'medium', 'low' ];
	const SEV_LABEL = {
		critical: __( 'Critical', 'goldseam' ),
		high: __( 'High', 'goldseam' ),
		medium: __( 'Medium', 'goldseam' ),
		low: __( 'Low', 'goldseam' ),
	};
	const CATEGORY_LABEL = {
		security: __( 'Security', 'goldseam' ),
		error: __( 'Errors', 'goldseam' ),
		structure: __( 'Structure', 'goldseam' ),
		standards: __( 'Standards', 'goldseam' ),
	};
	const FIX_LABEL = {
		format: __( 'Formatting only', 'goldseam' ),
		rewrite: __( 'Code change, needs review', 'goldseam' ),
		manual: __( 'Needs your decision', 'goldseam' ),
	};
	const FIX_NOTE = {
		format: __( 'Whitespace and layout. Correcting it cannot change what the code does.', 'goldseam' ),
		rewrite: __( 'Correcting it changes what the code does, so whoever makes the change should read it and test the page afterwards.', 'goldseam' ),
		manual: __( 'The right correction depends on how the site is meant to work. Someone who knows the site has to decide.', 'goldseam' ),
	};
	const SKIP_LABEL = {
		minified: __( 'Minified or bundled', 'goldseam' ),
		too_large: __( 'Larger than 512 KB', 'goldseam' ),
		unreadable: __( 'Not readable', 'goldseam' ),
	};

	const state = {
		view: 'overview',
		status: null,
		groups: null,
		groupsFor: 0,
		scanning: null,
		error: '',
		filters: { show: 'open', severity: 'all', category: 'all', lang: 'all' },
		detail: null,
		locations: {},
		snippets: {},
		selected: new Set(),
		returnFocus: null,
	};

	/* ---------- DOM helpers ---------- */

	function h( tag, props, ...children ) {
		const el = document.createElement( tag );
		if ( props ) {
			Object.keys( props ).forEach( ( key ) => {
				const value = props[ key ];
				if ( null === value || undefined === value || false === value ) {
					return;
				}
				if ( key.startsWith( 'on' ) && 'function' === typeof value ) {
					el.addEventListener( key.slice( 2 ).toLowerCase(), value );
				} else if ( 'className' === key ) {
					el.className = value;
				} else if ( 'style' === key ) {
					el.setAttribute( 'style', value );
				} else if ( true === value ) {
					el.setAttribute( key, '' );
				} else {
					el.setAttribute( key, String( value ) );
				}
			} );
		}
		append( el, children );
		return el;
	}

	function append( el, children ) {
		children.forEach( ( child ) => {
			if ( null === child || undefined === child || false === child ) {
				return;
			}
			if ( Array.isArray( child ) ) {
				append( el, child );
			} else if ( child instanceof Node ) {
				el.appendChild( child );
			} else {
				el.appendChild( document.createTextNode( String( child ) ) );
			}
		} );
	}

	function formatDate( iso ) {
		if ( ! iso ) {
			return '';
		}
		const d = new Date( iso );
		return d.toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } );
	}

	function hitLabel( n ) {
		/* translators: %d: line number. */
		return sprintf( __( 'Line %d, the line reported:', 'goldseam' ), n );
	}

	function errorText( err ) {
		if ( err && err.message ) {
			return err.message;
		}
		return __( 'The request failed. Check your connection and try again.', 'goldseam' );
	}

	/* ---------- Data ---------- */

	async function loadStatus() {
		state.status = await apiFetch( { path: '/goldseam/v1/status' } );
		const latest = state.status.latest;
		if ( latest && state.groupsFor !== latest.id ) {
			state.groups = null;
		}
		if ( state.status.running && ! state.scanning ) {
			runScan( state.status.running );
		}
	}

	async function loadGroups() {
		const latest = state.status && state.status.latest;
		if ( ! latest ) {
			return;
		}
		state.groups = await apiFetch( { path: '/goldseam/v1/scans/' + latest.id + '/groups' } );
		state.groupsFor = latest.id;
	}

	async function refresh() {
		try {
			await loadStatus();
			if ( 'findings' === state.view || state.detail ) {
				await loadGroups();
			}
			state.error = '';
		} catch ( err ) {
			state.error = errorText( err );
		}
		render();
	}

	async function startScan() {
		if ( state.scanning ) {
			return;
		}
		state.error = '';
		try {
			const progress = await apiFetch( { path: '/goldseam/v1/scans', method: 'POST' } );
			await runScan( progress );
		} catch ( err ) {
			state.scanning = null;
			state.error = errorText( err );
			render();
		}
	}

	async function runScan( progress ) {
		state.scanning = progress;
		render();
		try {
			while ( state.scanning && 'running' === state.scanning.status ) {
				const before = state.scanning.files_done;
				state.scanning = await apiFetch( {
					path: '/goldseam/v1/scans/' + state.scanning.id + '/step',
					method: 'POST',
				} );
				render();
				// No progress means another tab or WP-CLI holds the batch lock: wait instead of
				// sending a stream of requests that each return at once.
				if ( state.scanning && 'running' === state.scanning.status && state.scanning.files_done === before ) {
					await new Promise( ( resolve ) => setTimeout( resolve, 2000 ) );
				}
			}
			state.scanning = null;
			state.locations = {};
			state.snippets = {};
			state.groups = null;
			await refresh();
			announce( __( 'Scan finished.', 'goldseam' ) );
		} catch ( err ) {
			state.error = sprintf(
				/* translators: %s: error message. */
				__( 'The scan stopped: %s You can start it again; files already checked are not checked twice.', 'goldseam' ),
				errorText( err )
			);
			state.scanning = null;
			render();
		}
	}

	async function loadLocations( group ) {
		const id = state.status.latest.id;
		state.locations[ group ] = await apiFetch( {
			path: '/goldseam/v1/scans/' + id + '/locations?group=' + encodeURIComponent( group ),
		} );
	}

	async function loadSnippet( findingId ) {
		state.snippets[ findingId ] = { loading: true };
		renderDetail();
		try {
			state.snippets[ findingId ] = await apiFetch( { path: '/goldseam/v1/findings/' + findingId + '/source' } );
		} catch ( err ) {
			state.snippets[ findingId ] = { error: errorText( err ) };
		}
		renderDetail();
	}

	async function setIgnored( fingerprints, reason ) {
		const isIgnore = null !== reason;
		await apiFetch( {
			path: '/goldseam/v1/ignores',
			method: isIgnore ? 'POST' : 'DELETE',
			data: isIgnore ? { fingerprints, reason } : { fingerprints },
		} );
		state.selected.clear();
		const group = state.detail;
		await Promise.all( [ loadStatus(), loadGroups(), group ? loadLocations( group ) : null ] );
		announce( isIgnore ? __( 'Findings ignored.', 'goldseam' ) : __( 'Findings reopened.', 'goldseam' ) );
		render();
	}

	/**
	 * One CSV cell. File names and messages come from the scanned theme, which is untrusted:
	 * a value starting with =, +, -, @, tab or carriage return would run as a formula in Excel
	 * or Sheets, so it is prefixed with an apostrophe (OWASP CSV injection guidance).
	 *
	 * @param {*} v Value.
	 * @return {string} Quoted cell.
	 */
	function csvCell( v ) {
		let s = String( null === v || undefined === v ? '' : v );
		if ( /^[=+\-@\t\r\n]/.test( s ) ) {
			s = "'" + s;
		}
		return '"' + s.replace( /"/g, '""' ) + '"';
	}

	async function exportCsv() {
		const latest = state.status.latest;
		let rows;
		try {
			rows = await apiFetch( { path: '/goldseam/v1/scans/' + latest.id + '/export' } );
		} catch ( err ) {
			state.error = errorText( err );
			render();
			announce( __( 'CSV export failed.', 'goldseam' ) + ' ' + state.error );
			return;
		}
		const cols = [ 'severity', 'category', 'lang', 'root', 'path', 'line', 'rule', 'message', 'fix_type', 'status', 'ignore_reason' ];
		const csv = '\uFEFF' + [ cols.join( ',' ) ].concat( rows.map( ( r ) => cols.map( ( c ) => csvCell( r[ c ] ) ).join( ',' ) ) ).join( '\r\n' );
		const url = URL.createObjectURL( new Blob( [ csv ], { type: 'text/csv;charset=utf-8' } ) );
		const a = h( 'a', { href: url, download: 'code-health-' + latest.theme + '-' + latest.id + '.csv' } );
		document.body.appendChild( a );
		a.click();
		a.remove();
		setTimeout( () => URL.revokeObjectURL( url ), 1000 );
	}

	/* ---------- Navigation ---------- */

	function go( view ) {
		state.view = view;
		if ( window.location.hash !== '#' + view ) {
			window.history.replaceState( null, '', '#' + view );
		}
		if ( 'findings' === view && ! state.groups && state.status && state.status.latest ) {
			loadGroups().then( render ).catch( ( err ) => {
				state.error = errorText( err );
				render();
			} );
		}
		render();
	}

	async function openDetail( group, trigger ) {
		state.returnFocus = trigger || document.activeElement;
		state.detail = group;
		state.selected.clear();
		renderDetail();
		try {
			if ( ! state.groups ) {
				await loadGroups();
			}
			if ( ! state.locations[ group ] ) {
				await loadLocations( group );
			}
		} catch ( err ) {
			state.error = errorText( err );
		}
		renderDetail();
	}

	function closeDetail() {
		state.detail = null;
		renderDetail();
		if ( state.returnFocus && document.body.contains( state.returnFocus ) ) {
			state.returnFocus.focus();
		}
	}

	/* ---------- Rendering ---------- */

	const live = h( 'div', { className: 'screen-reader-text', 'aria-live': 'polite' } );
	const detailHost = h( 'div' );

	function announce( text ) {
		live.textContent = '';
		setTimeout( () => {
			live.textContent = text;
		}, 50 );
	}

	function render() {
		const focusedId = document.activeElement && document.activeElement.id;
		root.textContent = '';
		root.appendChild( live );

		if ( ! state.status ) {
			root.appendChild(
				state.error
					? notice( 'error', state.error )
					: h( 'p', { className: 'gs-loading' }, __( 'Loading…', 'goldseam' ) )
			);
			return;
		}

		const openCount = state.status.latest ? state.status.latest.totals.groups : null;
		const openTotal = openCount ? SEVERITIES.reduce( ( n, s ) => n + openCount[ s ], 0 ) : 0;

		root.appendChild(
			h(
				'nav',
				{ className: 'gs-tabs', 'aria-label': __( 'Code Health sections', 'goldseam' ) },
				tab( 'overview', __( 'Overview', 'goldseam' ) ),
				tab( 'findings', __( 'Findings', 'goldseam' ), openTotal ),
				tab( 'details', __( 'Scan details', 'goldseam' ) )
			)
		);

		if ( state.error ) {
			root.appendChild( notice( 'error', state.error ) );
		}

		const main = h( 'div', { className: 'gs-main' } );
		if ( 'findings' === state.view ) {
			main.appendChild( findingsView() );
		} else if ( 'details' === state.view ) {
			main.appendChild( detailsView() );
		} else {
			main.appendChild( overviewView() );
		}
		root.appendChild( main );
		root.appendChild( detailHost );
		renderDetail();

		if ( focusedId ) {
			const again = document.getElementById( focusedId );
			if ( again ) {
				again.focus();
			}
		}
	}

	function tab( id, label, count ) {
		const current = state.view === id;
		return h(
			'button',
			{
				type: 'button',
				id: 'gs-tab-' + id,
				className: 'gs-tab' + ( current ? ' is-current' : '' ),
				'aria-current': current ? 'page' : null,
				onClick: () => go( id ),
			},
			label,
			count ? h( 'span', { className: 'gs-count' }, count ) : null
		);
	}

	function notice( type, text ) {
		return h( 'div', { className: 'notice inline notice-' + type }, h( 'p', null, text ) );
	}

	function scanButton( primary ) {
		const running = !! state.scanning;
		const label = running
			? sprintf(
				/* translators: %d: percent complete. */
				__( 'Scanning… %d%%', 'goldseam' ),
				state.scanning.percent || 0
			)
			: ( state.status.latest ? __( 'Scan again', 'goldseam' ) : __( 'Scan theme', 'goldseam' ) );
		return h(
			'button',
			{
				type: 'button',
				id: 'gs-scan',
				className: 'button ' + ( primary ? 'button-primary' : 'button-secondary' ) + ' gs-btn',
				disabled: running,
				onClick: startScan,
			},
			label
		);
	}

	function progressBar() {
		if ( ! state.scanning ) {
			return null;
		}
		const p = state.scanning;
		return h(
			'div',
			{ className: 'gs-progress' },
			h(
				'div',
				{
					className: 'gs-bar',
					role: 'progressbar',
					'aria-valuemin': 0,
					'aria-valuemax': 100,
					'aria-valuenow': p.percent,
					'aria-label': __( 'Scan progress', 'goldseam' ),
				},
				h( 'i', { style: 'width:' + Math.max( 2, p.percent ) + '%' } )
			),
			h(
				'p',
				{ className: 'gs-muted' },
				sprintf(
					/* translators: 1: files checked, 2: total files. */
					__( '%1$d of %2$d files checked. You can leave this page; the scan continues when you come back.', 'goldseam' ),
					p.files_done,
					p.files_total
				)
			)
		);
	}

	function ring( score ) {
		const r = 52;
		const c = 2 * Math.PI * r;
		const tone = score >= 85 ? 'good' : ( score >= 60 ? 'warn' : 'bad' );
		const ns = 'http://www.w3.org/2000/svg';
		const el = document.createElementNS( ns, 'svg' );
		el.setAttribute( 'viewBox', '0 0 128 128' );
		el.setAttribute( 'aria-hidden', 'true' );
		const bg = document.createElementNS( ns, 'circle' );
		const fg = document.createElementNS( ns, 'circle' );
		[ bg, fg ].forEach( ( circle ) => {
			circle.setAttribute( 'cx', '64' );
			circle.setAttribute( 'cy', '64' );
			circle.setAttribute( 'r', String( r ) );
		} );
		bg.setAttribute( 'class', 'gs-ring-bg' );
		fg.setAttribute( 'class', 'gs-ring-fg' );
		fg.setAttribute( 'stroke-dasharray', String( c ) );
		fg.setAttribute( 'stroke-dashoffset', String( c * ( 1 - score / 100 ) ) );
		fg.setAttribute( 'transform', 'rotate(-90 64 64)' );
		el.appendChild( bg );
		el.appendChild( fg );
		return h(
			'div',
			{ className: 'gs-ring gs-ring-' + tone, role: 'img', 'aria-label': sprintf( /* translators: %d: score from 0 to 100. */ __( 'Code health score %d out of 100', 'goldseam' ), score ) },
			el,
			h( 'div', { className: 'gs-ring-num', 'aria-hidden': 'true' }, h( 'b', null, score ), h( 'span', null, __( 'of 100', 'goldseam' ) ) )
		);
	}

	function overviewView() {
		const status = state.status;
		const latest = status.latest;
		const wrap = h( 'div', { className: 'gs-stack' } );

		if ( status.environment.missing.length ) {
			wrap.appendChild(
				notice(
					'error',
					sprintf(
						/* translators: %s: PHP extension names. */
						__( 'Your server is missing PHP extensions the scanner needs: %s. Ask your host to enable them.', 'goldseam' ),
						status.environment.missing.join( ', ' )
					)
				)
			);
		}

		if ( ! latest ) {
			wrap.appendChild(
				h(
					'section',
					{ className: 'gs-panel gs-empty' },
					h( 'h2', null, sprintf( /* translators: %s: date and time of the scan. */ __( 'Scan %s', 'goldseam' ), status.theme.name ) ),
					h(
						'p',
						null,
						__( 'The scan reads every PHP, CSS and JavaScript file in your active theme, and its parent theme if it has one. It usually takes under a minute and does not change anything.', 'goldseam' )
					),
					h( 'div', { className: 'gs-actions' }, scanButton( true ) ),
					progressBar()
				)
			);
			return wrap;
		}

		const t = latest.totals;
		let headline;
		if ( 0 === t.open ) {
			headline = __( 'No open findings', 'goldseam' );
		} else if ( t.groups.critical ) {
			headline = sprintf( /* translators: %d: number of critical problems. */ _n( '%d critical problem needs attention first', '%d critical problems need attention first', t.groups.critical, 'goldseam' ), t.groups.critical );
		} else if ( t.groups.high ) {
			headline = sprintf( /* translators: %d: number of high-severity problems. */ _n( '%d high-severity problem to review', '%d high-severity problems to review', t.groups.high, 'goldseam' ), t.groups.high );
		} else {
			headline = __( 'No critical or high-severity problems', 'goldseam' );
		}

		const themeLine = latest.summary.themes && latest.summary.themes.theme
			? latest.summary.themes.theme.name + ' ' + latest.summary.themes.theme.version
			: latest.theme;

		wrap.appendChild(
			h(
				'section',
				{ className: 'gs-panel gs-health' },
				ring( t.score ),
				h(
					'div',
					{ className: 'gs-health-body' },
					h( 'h2', null, headline ),
					h(
						'p',
						{ className: 'gs-muted' },
						sprintf(
							/* translators: 1: theme name and version, 2: date, 3: file count. */
							__( '%1$s · scanned %2$s · %3$d files', 'goldseam' ),
							themeLine,
							formatDate( latest.finished_at || latest.started_at ),
							latest.files_total
						)
					),
					latest.stale ? notice( 'warning', __( 'The active theme or its version has changed since this scan. Scan again to see current results.', 'goldseam' ) ) : null,
					h(
						'div',
						{ className: 'gs-sevrow' },
						SEVERITIES.map( ( s ) =>
							h(
								'button',
								{
									type: 'button',
									className: 'gs-sev gs-sev-' + s,
									onClick: () => {
										state.filters.severity = s;
										state.filters.show = 'open';
										go( 'findings' );
									},
									'aria-label': sprintf( /* translators: 1: number of issues, 2: severity name. */ __( '%1$d open %2$s-severity issues. Show them.', 'goldseam' ), t.groups[ s ], SEV_LABEL[ s ] ),
								},
								h( 'b', null, t.groups[ s ] ),
								h( 'span', null, SEV_LABEL[ s ] )
							)
						)
					),
					h(
						'div',
						{ className: 'gs-actions' },
						h( 'button', { type: 'button', className: 'button button-primary gs-btn', onClick: () => go( 'findings' ) }, __( 'Review findings', 'goldseam' ) ),
						scanButton( false ),
						h( 'button', { type: 'button', className: 'button-link gs-link', onClick: exportCsv }, __( 'Download CSV', 'goldseam' ) )
					),
					progressBar(),
					h(
						'details',
						{ className: 'gs-howscore' },
						h( 'summary', null, __( 'How the score works', 'goldseam' ) ),
						h(
							'p',
							null,
							__( 'Each open issue type costs points: critical 15, high 8, medium 3. Low-severity issues cost 1 point each, up to 10 in total, so formatting alone cannot sink the score. Ignored findings do not count.', 'goldseam' )
						)
					)
				)
			)
		);

		const grid = h( 'div', { className: 'gs-grid' } );
		grid.appendChild( fixFirstPanel( latest.top ) );
		grid.appendChild( themePanel( latest.summary.themes || {} ) );
		wrap.appendChild( grid );

		return wrap;
	}

	function fixFirstPanel( top ) {
		return h(
			'section',
			{ className: 'gs-panel' },
			h( 'h3', null, __( 'Fix first', 'goldseam' ) ),
			top.length
				? h(
					'ul',
					{ className: 'gs-mini' },
					top.map( ( g ) =>
						h(
							'li',
							null,
							h(
								'button',
								{ type: 'button', className: 'gs-mini-row', onClick: ( e ) => openDetail( g.group, e.currentTarget ) },
								h( 'span', { className: 'gs-dot gs-bg-' + g.severity, 'aria-hidden': 'true' } ),
								h(
									'span',
									null,
									h( 'span', { className: 'screen-reader-text' }, SEV_LABEL[ g.severity ] + ': ' ),
									h( 'b', null, g.title ),
									h( 'code', null, g.first + ( g.open > 1 ? ' ' + sprintf( /* translators: %d: number of further items. */ __( '+%d more', 'goldseam' ), g.open - 1 ) : '' ) )
								)
							)
						)
					)
				)
				: h( 'p', { className: 'gs-muted' }, __( 'Nothing above low severity is open.', 'goldseam' ) )
		);
	}

	function themePanel( themes ) {
		const rows = [];
		[ 'theme', 'parent' ].forEach( ( key ) => {
			const t = themes[ key ];
			if ( ! t ) {
				return;
			}
			rows.push(
				h(
					'div',
					{ className: 'gs-theme' },
					h( 'div', null, h( 'b', null, t.name + ' ' + t.version ), h( 'span', { className: 'gs-tag' }, t.label ) ),
					h( 'p', { className: 'gs-muted' }, t.note )
				)
			);
		} );
		return h(
			'section',
			{ className: 'gs-panel' },
			h( 'h3', null, __( 'Who owns this code', 'goldseam' ) ),
			rows,
			h( 'p', { className: 'gs-readonly' }, __( 'Goldseam only reads files. It has not changed anything in your theme.', 'goldseam' ) )
		);
	}

	function filteredGroups() {
		const f = state.filters;
		return ( state.groups || [] ).filter( ( g ) => {
			const count = 'open' === f.show ? g.open : g.ignored;
			if ( count < 1 ) {
				return false;
			}
			if ( 'all' !== f.severity && g.severity !== f.severity ) {
				return false;
			}
			if ( 'all' !== f.category && g.category !== f.category ) {
				return false;
			}
			return 'all' === f.lang || g.langs.includes( f.lang );
		} );
	}

	function chips( name, label, options ) {
		return h(
			'div',
			{ className: 'gs-chips', role: 'group', 'aria-label': label },
			options.map( ( [ value, text ] ) => {
				const on = state.filters[ name ] === value;
				return h(
					'button',
					{
						type: 'button',
						id: 'gs-f-' + name + '-' + value,
						className: 'gs-chip' + ( on ? ' is-on' : '' ) + ( SEV_LABEL[ value ] ? ' gs-chip-' + value : '' ),
						'aria-pressed': on ? 'true' : 'false',
						onClick: () => {
							state.filters[ name ] = value;
							render();
						},
					},
					text
				);
			} )
		);
	}

	function findingsView() {
		const latest = state.status.latest;
		if ( ! latest ) {
			return h( 'section', { className: 'gs-panel gs-empty' }, h( 'p', null, __( 'No scan yet.', 'goldseam' ) ), h( 'div', { className: 'gs-actions' }, scanButton( true ) ), progressBar() );
		}
		if ( ! state.groups ) {
			return h( 'p', { className: 'gs-loading' }, __( 'Loading findings…', 'goldseam' ) );
		}

		const f = state.filters;
		const openN = state.groups.filter( ( g ) => g.open > 0 ).length;
		const ignN = state.groups.filter( ( g ) => g.ignored > 0 ).length;
		const list = filteredGroups();

		return h(
			'div',
			{ className: 'gs-stack' },
			h(
				'div',
				{ className: 'gs-filterbar' },
				h(
					'div',
					{ className: 'gs-seg', role: 'group', 'aria-label': __( 'Status', 'goldseam' ) },
					[ [ 'open', __( 'Open', 'goldseam' ), openN ], [ 'ignored', __( 'Ignored', 'goldseam' ), ignN ] ].map( ( [ v, t, n ] ) =>
						h(
							'button',
							{
								type: 'button',
								id: 'gs-show-' + v,
								className: f.show === v ? 'is-on' : '',
								'aria-pressed': f.show === v ? 'true' : 'false',
								onClick: () => {
									f.show = v;
									render();
								},
							},
							t,
							' ',
							h( 'i', null, n )
						)
					)
				),
				chips( 'severity', __( 'Severity', 'goldseam' ), [ [ 'all', __( 'All severities', 'goldseam' ) ] ].concat( SEVERITIES.map( ( s ) => [ s, SEV_LABEL[ s ] ] ) ) ),
				chips( 'category', __( 'Type', 'goldseam' ), [ [ 'all', __( 'All types', 'goldseam' ) ] ].concat( Object.keys( CATEGORY_LABEL ).map( ( c ) => [ c, CATEGORY_LABEL[ c ] ] ) ) ),
				chips( 'lang', __( 'Language', 'goldseam' ), [ [ 'all', __( 'All files', 'goldseam' ) ], [ 'PHP', 'PHP' ], [ 'CSS', 'CSS' ], [ 'JS', 'JavaScript' ] ] )
			),
			list.length
				? h( 'ul', { className: 'gs-list' }, list.map( groupRow ) )
				: h(
					'p',
					{ className: 'gs-empty-list' },
					'open' === f.show
						? __( 'No open findings match these filters.', 'goldseam' )
						: __( 'Nothing ignored yet. When you ignore a finding, it moves here with your reason.', 'goldseam' )
				)
		);
	}

	function groupRow( g ) {
		const count = 'open' === state.filters.show ? g.open : g.ignored;
		return h(
			'li',
			null,
			h(
				'button',
				{ type: 'button', className: 'gs-row gs-line-' + g.severity, onClick: ( e ) => openDetail( g.group, e.currentTarget ) },
				h(
					'span',
					{ className: 'gs-row-top' },
					h( 'span', { className: 'gs-pill gs-bg-' + g.severity }, SEV_LABEL[ g.severity ] ),
					h( 'span', { className: 'gs-tag' }, CATEGORY_LABEL[ g.category ] || g.category ),
					g.langs.map( ( l ) => h( 'span', { className: 'gs-tag' }, l ) )
				),
				h( 'b', { className: 'gs-row-title' }, g.title ),
				h(
					'span',
					{ className: 'gs-row-meta' },
					sprintf( /* translators: %d: number of places in the code. */ _n( '%d place', '%d places', count, 'goldseam' ), count ),
					' · ',
					sprintf( /* translators: %d: number of files. */ _n( '%d file', '%d files', g.files, 'goldseam' ), g.files ),
					' · ',
					h( 'span', { className: 'gs-fix gs-fix-' + g.fix_type }, FIX_LABEL[ g.fix_type ] )
				),
				h( 'code', null, g.first )
			)
		);
	}

	function detailsView() {
		const status = state.status;
		const latest = status.latest;
		const env = status.environment;
		const summary = latest ? latest.summary : null;

		const libs = Object.keys( env.libraries ).map( ( name ) => h( 'li', null, name + ' ' + env.libraries[ name ] ) );

		return h(
			'div',
			{ className: 'gs-stack' },
			summary
				? h(
					'section',
					{ className: 'gs-panel' },
					h( 'h3', null, __( 'What was checked', 'goldseam' ) ),
					h(
						'div',
						{ className: 'gs-pipe' },
						pipeStep( 'PHP', summary.files_by_lang.PHP, __( 'Syntax for your PHP version, functions removed from PHP, WordPress Coding Standards (security, database, escaping, nonces), request data reaching includes, output and unserialize(), AJAX handlers without checks, complexity.', 'goldseam' ) ),
						pipeStep( 'CSS', summary.files_by_lang.CSS, __( 'Parse errors, duplicate properties, obsolete vendor prefixes, @import, empty rules, colour format, indentation, heavy !important use.', 'goldseam' ) ),
						pipeStep( 'JavaScript', summary.files_by_lang.JS, __( 'Syntax, HTML written into the page, code built from strings, loose comparisons, console and debugger statements, indentation.', 'goldseam' ) )
					),
					h(
						'p',
						{ className: 'gs-muted' },
						__( 'CSS and JavaScript are checked against a subset of the WordPress standards that runs in PHP. The full official rule sets need Node.js tools that most hosting does not provide.', 'goldseam' )
					)
				)
				: null,
			summary && summary.skipped_count
				? h(
					'section',
					{ className: 'gs-panel' },
					h( 'h3', null, sprintf( /* translators: %d: number of files. */ _n( '%d file skipped', '%d files skipped', summary.skipped_count, 'goldseam' ), summary.skipped_count ) ),
					h( 'p', { className: 'gs-muted' }, __( 'Minified, bundled and very large files are usually third-party libraries. Folders named vendor and node_modules are not read at all.', 'goldseam' ) ),
					h(
						'ul',
						{ className: 'gs-files' },
						summary.skipped.map( ( s ) => h( 'li', null, h( 'code', null, s.path ), ' ', h( 'span', { className: 'gs-tag' }, SKIP_LABEL[ s.reason ] || s.reason ) ) )
					)
				)
				: null,
			summary && summary.engine_errors && summary.engine_errors.length
				? h(
					'section',
					{ className: 'gs-panel' },
					h( 'h3', null, __( 'Files the scanner could not finish', 'goldseam' ) ),
					h( 'p', { className: 'gs-muted' }, __( 'Results for these files may be incomplete.', 'goldseam' ) ),
					h( 'ul', { className: 'gs-files' }, summary.engine_errors.map( ( e ) => h( 'li', null, h( 'code', null, e.path ), ' ', e.engine + ': ' + e.message ) ) )
				)
				: null,
			h(
				'section',
				{ className: 'gs-panel' },
				h( 'h3', null, __( 'Environment', 'goldseam' ) ),
				h(
					'dl',
					{ className: 'gs-facts' },
					fact( __( 'PHP', 'goldseam' ), env.php ),
					fact( __( 'WordPress', 'goldseam' ), env.wp ),
					fact( __( 'Goldseam', 'goldseam' ), env.plugin ),
					fact( __( 'Command line', 'goldseam' ), h( 'code', null, env.cli_hint ) )
				),
				h( 'h4', null, __( 'Bundled analysis libraries', 'goldseam' ) ),
				h( 'ul', { className: 'gs-libs' }, libs )
			),
			supportPanel()
		);
	}

	function supportPanel() {
		const config = window.goldseamConfig || {};
		return h(
			'section',
			{ className: 'gs-panel' },
			h( 'h3', null, __( 'Help and support', 'goldseam' ) ),
			h(
				'p',
				null,
				__( 'User manual:', 'goldseam' ) + ' ',
				h( 'a', { href: config.manualUrl, target: '_blank', rel: 'noopener' }, config.manualUrl )
			),
			h(
				'p',
				null,
				__( 'Email:', 'goldseam' ) + ' ',
				h( 'a', { href: 'mailto:' + config.supportEmail }, config.supportEmail )
			),
			h( 'p', { className: 'gs-muted' }, __( 'Include your WordPress and PHP versions (shown above), your theme name and the exact message you see.', 'goldseam' ) )
		);
	}

	function pipeStep( name, count, text ) {
		return h(
			'div',
			{ className: 'gs-pipe-step' },
			h( 'b', null, name ),
			h( 'span', null, sprintf( /* translators: %d: number of files. */ _n( '%d file', '%d files', count || 0, 'goldseam' ), count || 0 ) ),
			h( 'p', null, text )
		);
	}

	function fact( label, value ) {
		return h( 'div', null, h( 'dt', null, label ), h( 'dd', null, value ) );
	}

	/* ---------- Detail drawer ---------- */

	function renderDetail() {
		detailHost.textContent = '';
		document.body.classList.toggle( 'gs-modal-open', !! state.detail );
		if ( ! state.detail ) {
			return;
		}

		const g = ( state.groups || [] ).find( ( x ) => x.group === state.detail );
		const locations = state.locations[ state.detail ];
		const showIgnored = 'ignored' === state.filters.show;

		const sheet = h(
			'div',
			{ className: 'gs-sheet', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'gs-detail-title', tabindex: '-1' },
			h(
				'div',
				{ className: 'gs-sheet-head' },
				g
					? h(
						'span',
						{ className: 'gs-row-top' },
						h( 'span', { className: 'gs-pill gs-bg-' + g.severity }, SEV_LABEL[ g.severity ] ),
						h( 'span', { className: 'gs-tag' }, CATEGORY_LABEL[ g.category ] || g.category ),
						g.langs.map( ( l ) => h( 'span', { className: 'gs-tag' }, l ) )
					)
					: h( 'span' ),
				h( 'button', { type: 'button', className: 'gs-x', id: 'gs-close', 'aria-label': __( 'Close', 'goldseam' ), onClick: closeDetail }, '×' )
			),
			h( 'h2', { id: 'gs-detail-title' }, g ? g.title : state.detail ),
			g ? h( 'h4', null, __( 'Why it matters', 'goldseam' ) ) : null,
			g ? h( 'p', null, g.why ) : null,
			g
				? h(
					'div',
					{ className: 'gs-fixbox gs-fixbox-' + g.fix_type },
					h( 'b', null, FIX_LABEL[ g.fix_type ] ),
					h( 'span', null, FIX_NOTE[ g.fix_type ] )
				)
				: null,
			h( 'p', { className: 'gs-rule' }, __( 'Rule:', 'goldseam' ) + ' ' + state.detail ),
			h( 'h4', null, __( 'Where', 'goldseam' ) ),
			locations ? locationList( locations, showIgnored ) : h( 'p', { className: 'gs-loading' }, __( 'Loading…', 'goldseam' ) )
		);

		const scrim = h( 'div', {
			className: 'gs-scrim',
			onClick: ( e ) => {
				if ( e.target === scrim ) {
					closeDetail();
				}
			},
		} );
		scrim.appendChild( sheet );
		detailHost.appendChild( scrim );

		sheet.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) {
				closeDetail();
			} else if ( 'Tab' === e.key ) {
				trapFocus( sheet, e );
			}
		} );

		if ( ! sheet.contains( document.activeElement ) ) {
			const close = sheet.querySelector( '#gs-close' );
			if ( close ) {
				close.focus();
			}
		}
	}

	function trapFocus( container, e ) {
		const items = container.querySelectorAll( 'button, [href], input, textarea, select, summary, [tabindex]:not([tabindex="-1"])' );
		if ( ! items.length ) {
			return;
		}
		const first = items[ 0 ];
		const last = items[ items.length - 1 ];
		if ( e.shiftKey && document.activeElement === first ) {
			last.focus();
			e.preventDefault();
		} else if ( ! e.shiftKey && document.activeElement === last ) {
			first.focus();
			e.preventDefault();
		}
	}

	function locationList( locations, showIgnored ) {
		const shown = locations.filter( ( l ) => l.ignored === showIgnored );
		const selectable = shown.map( ( l ) => l.fingerprint );
		const selectedHere = selectable.filter( ( fp ) => state.selected.has( fp ) );

		const list = h(
			'ul',
			{ className: 'gs-locs' },
			shown.map( ( l ) => {
				const snippet = state.snippets[ l.id ];
				const checkId = 'gs-sel-' + l.id;
				return h(
					'li',
					null,
					h(
						'div',
						{ className: 'gs-loc-head' },
						h( 'input', {
							type: 'checkbox',
							id: checkId,
							checked: state.selected.has( l.fingerprint ),
							onChange: ( e ) => {
								if ( e.target.checked ) {
									state.selected.add( l.fingerprint );
								} else {
									state.selected.delete( l.fingerprint );
								}
								renderDetail();
							},
						} ),
						h(
							'label',
							{ for: checkId },
							h( 'code', null, ( 'parent' === l.root ? __( 'parent theme', 'goldseam' ) + ' / ' : '' ) + l.path + ':' + l.line ),
							h( 'span', { className: 'gs-loc-msg' }, l.message )
						)
					),
					l.ignored ? h( 'p', { className: 'gs-ignored-reason' }, sprintf( /* translators: %s: the reason given for ignoring. */ __( 'Ignored: %s', 'goldseam' ), l.ignore_reason ) ) : null,
					h(
						'button',
						{
							type: 'button',
							id: 'gs-code-' + l.id,
							className: 'button-link gs-link',
							'aria-expanded': snippet && ! snippet.hidden ? 'true' : 'false',
							onClick: () => {
								if ( snippet && ! snippet.loading ) {
									snippet.hidden = ! snippet.hidden;
									renderDetail();
								} else if ( ! snippet ) {
									loadSnippet( l.id );
								}
							},
						},
						snippet && ! snippet.hidden ? __( 'Hide code', 'goldseam' ) : __( 'Show code', 'goldseam' )
					),
					snippet && ! snippet.hidden ? codeView( snippet ) : null
				);
			} )
		);

		if ( ! shown.length ) {
			return h( 'p', { className: 'gs-muted' }, showIgnored ? __( 'None of these are ignored.', 'goldseam' ) : __( 'All of these are ignored.', 'goldseam' ) );
		}

		const truncated = locations.length >= 500
			? h( 'p', { className: 'gs-muted' }, __( 'Showing the first 500 places. Download the CSV for the full list.', 'goldseam' ) )
			: null;

		return h( 'div', null, list, truncated, actionBar( selectable, selectedHere, showIgnored ) );
	}

	function codeView( snippet ) {
		if ( snippet.loading ) {
			return h( 'p', { className: 'gs-loading' }, __( 'Loading code…', 'goldseam' ) );
		}
		if ( snippet.error ) {
			return notice( 'error', snippet.error );
		}
		return h(
			'div',
			{ className: 'gs-code', role: 'region', 'aria-label': sprintf( /* translators: %d: line number. */ __( 'Code around line %d', 'goldseam' ), snippet.line ) },
			snippet.lines.map( ( row ) =>
				h(
					'div',
					{ className: 'gs-code-line' + ( row.n === snippet.line ? ' is-hit' : '' ) },
					h( 'span', { className: 'gs-ln', 'aria-hidden': 'true' }, row.n ),
					row.n === snippet.line ? h( 'span', { className: 'screen-reader-text' }, hitLabel( row.n ) ) : null,
					h( 'pre', null, row.text || ' ' )
				)
			)
		);
	}

	function actionBar( selectable, selectedHere, showIgnored ) {
		const targets = selectedHere.length ? selectedHere : selectable;
		const n = targets.length;
		const ignoreText = selectedHere.length
			? sprintf( /* translators: %d: number of selected places. */ _n( 'Ignore %d selected place', 'Ignore %d selected places', n, 'goldseam' ), n )
			: sprintf( _n( 'Ignore this place', 'Ignore all %d places', n, 'goldseam' ), n );

		if ( showIgnored ) {
			const reopenText = selectedHere.length
				? sprintf( /* translators: %d: number of selected places. */ _n( 'Reopen %d selected place', 'Reopen %d selected places', n, 'goldseam' ), n )
				: sprintf( _n( 'Reopen this place', 'Reopen all %d places', n, 'goldseam' ), n );
			return h(
				'div',
				{ className: 'gs-sheet-foot' },
				h( 'button', { type: 'button', className: 'button gs-btn', onClick: () => setIgnored( targets, null ).catch( showError ) }, reopenText )
			);
		}

		const reason = h( 'textarea', {
			id: 'gs-reason',
			rows: 2,
			maxlength: 500,
			placeholder: __( 'For example: value is escaped in the helper that builds it', 'goldseam' ),
		} );
		return h(
			'div',
			{ className: 'gs-sheet-foot' },
			h(
				'details',
				{ className: 'gs-ignore' },
				h( 'summary', null, ignoreText ),
				h( 'label', { for: 'gs-reason' }, __( 'Why is this safe to ignore? The reason is kept with the finding.', 'goldseam' ) ),
				reason,
				h(
					'button',
					{
						type: 'button',
						className: 'button gs-btn',
						onClick: () => {
							const text = reason.value.trim();
							if ( text.length < 3 ) {
								reason.setAttribute( 'aria-invalid', 'true' );
								reason.focus();
								announce( __( 'Write a short reason first.', 'goldseam' ) );
								return;
							}
							setIgnored( targets, text ).catch( showError );
						},
					},
					__( 'Ignore with this reason', 'goldseam' )
				)
			)
		);
	}

	function showError( err ) {
		state.error = errorText( err );
		render();
	}

	/* ---------- Issues screen ---------- */

	const LEVELS = [ 'fatal', 'error', 'warning', 'notice', 'deprecated' ];
	const LEVEL_LABEL = {
		fatal: __( 'Fatal', 'goldseam' ),
		error: __( 'Error', 'goldseam' ),
		warning: __( 'Warning', 'goldseam' ),
		notice: __( 'Notice', 'goldseam' ),
		deprecated: __( 'Deprecated', 'goldseam' ),
	};
	const LEVEL_SEV = { fatal: 'critical', error: 'high', warning: 'medium', notice: 'low', deprecated: 'low' };
	const STATUS_LABEL = {
		unresolved: __( 'Open', 'goldseam' ),
		resolved: __( 'Resolved', 'goldseam' ),
		ignored: __( 'Ignored', 'goldseam' ),
	};
	const KIND_LABEL = {
		plugin: __( 'Plugin', 'goldseam' ),
		'mu-plugin': __( 'Must-use plugin', 'goldseam' ),
		theme: __( 'Theme', 'goldseam' ),
		dropin: __( 'Drop-in', 'goldseam' ),
		core: __( 'WordPress', 'goldseam' ),
		page: __( 'This site\'s pages', 'goldseam' ),
		external: __( 'External script', 'goldseam' ),
		unknown: __( 'Unknown', 'goldseam' ),
	};

	const REQUEST_LABEL = {
		browser: __( 'Page open in a browser', 'goldseam' ),
		front: __( 'Front-end page', 'goldseam' ),
		admin: __( 'Admin screen', 'goldseam' ),
		rest: __( 'REST API', 'goldseam' ),
		ajax: __( 'Ajax request', 'goldseam' ),
		cron: __( 'Scheduled task (WP-Cron)', 'goldseam' ),
		cli: __( 'WP-CLI command', 'goldseam' ),
	};

	const iss = {
		tab: 'issues',
		summary: null,
		list: null,
		page: 1,
		error: '',
		saved: '',
		filters: { status: 'unresolved', level: '', source: '', component: '', search: '' },
		selected: new Set(),
		detail: null,
		sample: 0,
		returnFocus: null,
		busy: false,
	};

	function componentLabel( id ) {
		const parts = String( id || 'unknown' ).split( ':' );
		const kind = KIND_LABEL[ parts[ 0 ] ] || parts[ 0 ];
		return parts[ 1 ] ? kind + ': ' + parts[ 1 ] : kind;
	}

	function utc( mysql ) {
		return mysql ? new Date( String( mysql ).replace( ' ', 'T' ) + 'Z' ) : null;
	}

	function ago( mysql ) {
		const d = utc( mysql );
		if ( ! d ) {
			return '';
		}
		const secs = Math.round( ( d.getTime() - Date.now() ) / 1000 );
		const rtf = new Intl.RelativeTimeFormat( undefined, { numeric: 'auto' } );
		const steps = [ [ 60, 'second' ], [ 3600, 'minute', 60 ], [ 86400, 'hour', 3600 ], [ 2592000, 'day', 86400 ] ];
		const abs = Math.abs( secs );
		if ( abs < 60 ) {
			return __( 'just now', 'goldseam' );
		}
		for ( let i = 1; i < steps.length; i++ ) {
			if ( abs < steps[ i ][ 0 ] ) {
				return rtf.format( Math.round( secs / steps[ i ][ 2 ] ), steps[ i ][ 1 ] );
			}
		}
		return d.toLocaleDateString( undefined, { dateStyle: 'medium' } );
	}

	function exact( mysql ) {
		const d = utc( mysql );
		return d ? d.toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } ) : '';
	}

	const issLive = h( 'div', { className: 'screen-reader-text gs-live', 'aria-live': 'polite' } );

	function sayIssues( text ) {
		issLive.textContent = '';
		setTimeout( () => {
			issLive.textContent = text;
		}, 50 );
	}

	async function loadIssueSummary() {
		iss.summary = await apiFetch( { path: '/goldseam/v1/issues/summary' } );
	}

	async function loadIssueList() {
		const f = iss.filters;
		const q = new URLSearchParams( { page: String( iss.page ) } );
		Object.keys( f ).forEach( ( k ) => {
			if ( f[ k ] ) {
				q.set( k, f[ k ] );
			}
		} );
		iss.list = await apiFetch( { path: '/goldseam/v1/issues?' + q.toString() } );
	}

	async function reloadIssues( keepPage ) {
		if ( ! keepPage ) {
			iss.page = 1;
		}
		iss.error = '';
		try {
			await Promise.all( [ loadIssueSummary(), loadIssueList() ] );
		} catch ( err ) {
			iss.error = errorText( err );
		}
		const visible = new Set( ( iss.list ? iss.list.items : [] ).map( ( i ) => Number( i.id ) ) );
		iss.selected.forEach( ( id ) => {
			if ( ! visible.has( id ) ) {
				iss.selected.delete( id );
			}
		} );
		renderIssues();
	}

	async function setIssueStatus( ids, status ) {
		iss.busy = true;
		renderIssues();
		try {
			const res = await apiFetch( { path: '/goldseam/v1/issues/status', method: 'POST', data: { ids, status } } );
			iss.selected.clear();
			await reloadIssues( true );
			const n = res.updated;
			const text = {
				resolved: /* translators: %d: number of issues. */ _n( '%d issue marked as resolved.', '%d issues marked as resolved.', n, 'goldseam' ),
				ignored: /* translators: %d: number of issues. */ _n( '%d issue ignored.', '%d issues ignored.', n, 'goldseam' ),
				unresolved: /* translators: %d: number of issues. */ _n( '%d issue reopened.', '%d issues reopened.', n, 'goldseam' ),
			}[ status ];
			sayIssues( sprintf( text, n ) );
		} catch ( err ) {
			iss.error = errorText( err );
		} finally {
			iss.busy = false;
			renderIssues();
		}
	}

	function setFilter( name, value ) {
		iss.filters[ name ] = value;
		iss.selected.clear();
		reloadIssues( false );
	}

	function renderIssues() {
		const focusedId = document.activeElement && document.activeElement.id;
		root.textContent = '';
		root.appendChild( issLive );

		root.appendChild(
			h(
				'nav',
				{ className: 'gs-tabs', 'aria-label': __( 'Issues sections', 'goldseam' ) },
				issueTab( 'issues', __( 'Issues', 'goldseam' ), iss.summary ? iss.summary.open : 0 ),
				issueTab( 'settings', __( 'Settings', 'goldseam' ) )
			)
		);
		if ( iss.error ) {
			root.appendChild( notice( 'error', iss.error ) );
		}
		const main = h( 'div', { className: 'gs-main' } );
		if ( ! iss.summary ) {
			main.appendChild( iss.error ? h( 'span' ) : h( 'p', { className: 'gs-loading' }, __( 'Loading…', 'goldseam' ) ) );
		} else if ( 'settings' === iss.tab ) {
			main.appendChild( settingsView() );
		} else {
			main.appendChild( issuesView() );
		}
		root.appendChild( main );
		root.appendChild( detailHost );
		renderIssueDetail();

		if ( focusedId && ! iss.detail ) {
			const again = document.getElementById( focusedId );
			if ( again ) {
				again.focus();
			}
		}
	}

	function issueTab( id, label, count ) {
		const current = iss.tab === id;
		return h(
			'button',
			{
				type: 'button',
				id: 'gs-tab-' + id,
				className: 'gs-tab' + ( current ? ' is-current' : '' ),
				'aria-current': current ? 'page' : null,
				onClick: () => {
					iss.tab = id;
					iss.saved = '';
					window.history.replaceState( null, '', '#' + id );
					renderIssues();
				},
			},
			label,
			count ? h( 'span', { className: 'gs-count' }, count ) : null
		);
	}

	function issueChips( name, label, options ) {
		return h(
			'div',
			{ className: 'gs-chips', role: 'group', 'aria-label': label },
			options.map( ( [ value, text, sev ] ) => {
				const on = iss.filters[ name ] === value;
				return h(
					'button',
					{
						type: 'button',
						id: 'gs-f-' + name + '-' + ( value || 'all' ),
						className: 'gs-chip' + ( on ? ' is-on' : '' ) + ( sev ? ' gs-chip-' + sev : '' ),
						'aria-pressed': on ? 'true' : 'false',
						onClick: () => setFilter( name, value ),
					},
					text
				);
			} )
		);
	}

	function causesPanel() {
		const s = iss.summary;
		const causes = s.components || [];
		return h(
			'section',
			{ className: 'gs-panel gs-overview' },
			h(
				'div',
				{ className: 'gs-sevrow gs-levelrow' },
				LEVELS.map( ( l ) =>
					h(
						'button',
						{
							type: 'button',
							className: 'gs-sev gs-sev-' + LEVEL_SEV[ l ],
							'aria-pressed': iss.filters.level === l ? 'true' : 'false',
							onClick: () => {
								iss.filters.status = 'unresolved';
								setFilter( 'level', iss.filters.level === l ? '' : l );
							},
						},
						h( 'b', null, s.levels[ l ] || 0 ),
						h( 'span', null, LEVEL_LABEL[ l ] )
					)
				)
			),
			causes.length
				? h(
					'div',
					{ className: 'gs-causes' },
					h( 'h2', null, __( 'Open issues by cause', 'goldseam' ) ),
					h(
						'ul',
						null,
						causes.slice( 0, 6 ).map( ( c ) => {
							const on = iss.filters.component === c.id;
							return h(
								'li',
								null,
								h(
									'button',
									{
										type: 'button',
										className: 'gs-cause' + ( on ? ' is-on' : '' ),
										'aria-pressed': on ? 'true' : 'false',
										onClick: () => {
											iss.filters.status = 'unresolved';
											setFilter( 'component', on ? '' : c.id );
										},
									},
									h( 'span', { className: 'gs-cause-name' }, h( 'b', null, c.name ), ' ', h( 'span', null, KIND_LABEL[ c.type ] || c.type ) ),
									h( 'span', { className: 'gs-cause-n' }, sprintf( /* translators: %d: number of open issues. */ _n( '%d issue', '%d issues', c.count, 'goldseam' ), c.count ) )
								)
							);
						} )
					)
				)
				: null
		);
	}

	function issuesView() {
		const s = iss.summary;
		const f = iss.filters;
		const statusCount = { unresolved: s.open, resolved: s.resolved, ignored: s.ignored };

		if ( ! s.open && ! s.resolved && ! s.ignored ) {
			return h(
				'section',
				{ className: 'gs-panel gs-empty gs-firstrun' },
				h( 'img', { src: ( window.goldseamConfig || {} ).markUrl, alt: '', width: 40, height: 40 } ),
				h( 'h2', null, __( 'No errors recorded yet', 'goldseam' ) ),
				h( 'p', null, __( 'Goldseam records PHP errors and, if turned on in Settings, browser errors as they happen on your site. They appear here, grouped by the plugin or theme that caused them.', 'goldseam' ) )
			);
		}

		const searchBox = h( 'input', {
			type: 'search',
			id: 'gs-search',
			value: f.search,
			maxlength: 100,
			placeholder: __( 'Search messages and code', 'goldseam' ),
		} );
		const items = iss.list ? iss.list.items : [];
		const ids = items.map( ( i ) => Number( i.id ) );
		const allOn = ids.length > 0 && ids.every( ( id ) => iss.selected.has( id ) );
		const filtered = f.level || f.source || f.component || f.search;

		return h(
			'div',
			{ className: 'gs-stack' },
			s.open ? causesPanel() : null,
			h(
				'div',
				{ className: 'gs-filterbar' },
				h(
					'div',
					{ className: 'gs-filterbar-top' },
					h(
						'div',
						{ className: 'gs-seg', role: 'group', 'aria-label': __( 'Status', 'goldseam' ) },
						[ 'unresolved', 'resolved', 'ignored' ].map( ( v ) =>
							h(
								'button',
								{
									type: 'button',
									id: 'gs-show-' + v,
									className: f.status === v ? 'is-on' : '',
									'aria-pressed': f.status === v ? 'true' : 'false',
									onClick: () => setFilter( 'status', v ),
								},
								STATUS_LABEL[ v ],
								' ',
								h( 'i', null, statusCount[ v ] )
							)
						)
					),
					h(
						'form',
						{
							className: 'gs-search',
							role: 'search',
							onSubmit: ( e ) => {
								e.preventDefault();
								setFilter( 'search', searchBox.value.trim() );
							},
						},
						h( 'label', { className: 'screen-reader-text', for: 'gs-search' }, __( 'Search issues', 'goldseam' ) ),
						searchBox,
						h( 'button', { type: 'submit', className: 'button' }, __( 'Search', 'goldseam' ) )
					)
				),
				issueChips( 'level', __( 'Level', 'goldseam' ), [ [ '', __( 'All levels', 'goldseam' ) ] ].concat( LEVELS.map( ( l ) => [ l, LEVEL_LABEL[ l ], LEVEL_SEV[ l ] ] ) ) ),
				issueChips( 'source', __( 'Where it happened', 'goldseam' ), [ [ '', __( 'Server and browser', 'goldseam' ) ], [ 'php', __( 'Server (PHP)', 'goldseam' ) ], [ 'js', __( 'Browser (JavaScript)', 'goldseam' ) ] ] ),
				f.component
					? h(
						'p',
						{ className: 'gs-active-filter' },
						sprintf(
							/* translators: %s: plugin or theme, e.g. "Plugin: shop". */
							__( 'Showing issues caused by %s.', 'goldseam' ),
							componentLabel( f.component )
						),
						' ',
						h( 'button', { type: 'button', className: 'button-link gs-link', onClick: () => setFilter( 'component', '' ) }, __( 'Show all causes', 'goldseam' ) )
					)
					: null
			),
			items.length
				? h(
					'div',
					{ className: 'gs-bulk' + ( iss.selected.size ? ' is-active' : '' ) },
					h(
						'label',
						{ className: 'gs-bulk-all' },
						h( 'input', {
							type: 'checkbox',
							id: 'gs-select-all',
							checked: allOn,
							onChange: ( e ) => {
								ids.forEach( ( id ) => ( e.target.checked ? iss.selected.add( id ) : iss.selected.delete( id ) ) );
								renderIssues();
							},
						} ),
						iss.selected.size
							? sprintf( /* translators: %d: number of selected issues. */ _n( '%d selected', '%d selected', iss.selected.size, 'goldseam' ), iss.selected.size )
							: __( 'Select all on this page', 'goldseam' )
					),
					iss.selected.size ? bulkButtons() : null
				)
				: null,
			items.length
				? h( 'ul', { className: 'gs-list' }, items.map( issueRow ) )
				: h(
					'div',
					{ className: 'gs-empty-list' },
					h(
						'p',
						null,
						filtered
							? __( 'No issues match these filters.', 'goldseam' )
							: {
								unresolved: __( 'No open issues. New errors will appear here as soon as they happen.', 'goldseam' ),
								resolved: __( 'Nothing resolved yet. When you mark an issue as resolved, it moves here and reopens if the error comes back.', 'goldseam' ),
								ignored: __( 'Nothing ignored. Ignored issues stay here even if the error happens again.', 'goldseam' ),
							}[ f.status ]
					),
					filtered
						? h(
							'button',
							{
								type: 'button',
								className: 'button',
								onClick: () => {
									Object.assign( iss.filters, { level: '', source: '', component: '', search: '' } );
									reloadIssues( false );
								},
							},
							__( 'Clear filters', 'goldseam' )
						)
						: null
				),
			pager()
		);
	}

	function actionsFor( status ) {
		return {
			unresolved: [ [ 'resolved', __( 'Mark as resolved', 'goldseam' ), true ], [ 'ignored', __( 'Ignore', 'goldseam' ) ] ],
			resolved: [ [ 'unresolved', __( 'Reopen', 'goldseam' ), true ], [ 'ignored', __( 'Ignore', 'goldseam' ) ] ],
			ignored: [ [ 'unresolved', __( 'Stop ignoring', 'goldseam' ), true ] ],
		}[ status ];
	}

	function bulkButtons() {
		return h(
			'div',
			{ className: 'gs-actions' },
			actionsFor( iss.filters.status ).map( ( [ status, label, primary ] ) =>
				h(
					'button',
					{
						type: 'button',
						id: 'gs-bulk-' + status,
						className: 'button' + ( primary ? ' button-primary' : '' ),
						disabled: iss.busy,
						onClick: () => setIssueStatus( Array.from( iss.selected ), status ),
					},
					label
				)
			)
		);
	}

	function issueRow( i ) {
		const id = Number( i.id );
		const n = Number( i.times_seen );
		const box = 'gs-sel-' + id;
		return h(
			'li',
			{ className: 'gs-issue' },
			h( 'input', {
				type: 'checkbox',
				id: box,
				checked: iss.selected.has( id ),
				'aria-label': sprintf(
					/* translators: %s: issue title. */
					__( 'Select: %s', 'goldseam' ),
					i.title
				),
				onChange: ( e ) => {
					if ( e.target.checked ) {
						iss.selected.add( id );
					} else {
						iss.selected.delete( id );
					}
					renderIssues();
				},
			} ),
			h(
				'button',
				{ type: 'button', className: 'gs-row gs-line-' + LEVEL_SEV[ i.level ], onClick: ( e ) => openIssue( id, e.currentTarget ) },
				h(
					'span',
					{ className: 'gs-row-top' },
					h( 'span', { className: 'gs-pill gs-bg-' + LEVEL_SEV[ i.level ] }, LEVEL_LABEL[ i.level ] || i.level ),
					h( 'span', { className: 'gs-tag' }, componentLabel( i.component ) ),
					'js' === i.source ? h( 'span', { className: 'gs-tag' }, __( 'Browser', 'goldseam' ) ) : null,
					'1' === String( i.regressed ) ? h( 'span', { className: 'gs-tag gs-tag-regressed' }, __( 'Came back after being resolved', 'goldseam' ) ) : null
				),
				h( 'b', { className: 'gs-row-title' }, i.title ),
				h(
					'span',
					{ className: 'gs-row-meta' },
					sprintf( /* translators: %d: number of times the error happened. */ _n( 'Seen %d time', 'Seen %d times', n, 'goldseam' ), n ),
					' · ',
					sprintf(
						/* translators: %s: relative time, e.g. "5 minutes ago". */
						__( 'last %s', 'goldseam' ),
						ago( i.last_seen )
					),
					i.last_release ? ' · ' + i.last_release : ''
				),
				i.culprit ? h( 'code', null, i.culprit ) : null
			)
		);
	}

	function pager() {
		if ( ! iss.list || iss.list.total <= iss.list.per_page ) {
			return null;
		}
		const pages = Math.ceil( iss.list.total / iss.list.per_page );
		const goPage = ( p ) => {
			iss.page = p;
			reloadIssues( true );
		};
		return h(
			'nav',
			{ className: 'gs-pager', 'aria-label': __( 'Pages', 'goldseam' ) },
			h( 'button', { type: 'button', className: 'button', disabled: iss.page <= 1, onClick: () => goPage( iss.page - 1 ) }, __( 'Previous page', 'goldseam' ) ),
			h(
				'span',
				null,
				sprintf(
					/* translators: 1: current page, 2: number of pages. */
					__( 'Page %1$d of %2$d', 'goldseam' ),
					iss.page,
					pages
				)
			),
			h( 'button', { type: 'button', className: 'button', disabled: iss.page >= pages, onClick: () => goPage( iss.page + 1 ) }, __( 'Next page', 'goldseam' ) )
		);
	}

	async function openIssue( id, trigger ) {
		iss.returnFocus = trigger || document.activeElement;
		iss.detail = { id, data: null };
		iss.sample = 0;
		renderIssueDetail();
		try {
			iss.detail.data = await apiFetch( { path: '/goldseam/v1/issues/' + id } );
		} catch ( err ) {
			iss.detail.error = errorText( err );
		}
		renderIssueDetail();
	}

	function closeIssue() {
		iss.detail = null;
		renderIssueDetail();
		if ( iss.returnFocus && document.body.contains( iss.returnFocus ) ) {
			iss.returnFocus.focus();
		}
	}

	function frameList( frames ) {
		const appFrames = frames.filter( ( fr ) => fr.in_app );
		const other = frames.length - appFrames.length;
		const showAll = iss.detail.allFrames || ! appFrames.length;
		const shown = showAll ? frames : appFrames;
		return h(
			'div',
			{ className: 'gs-frames' },
			h(
				'ol',
				null,
				shown.map( ( fr ) =>
					h(
						'li',
						{ className: fr.in_app ? 'is-app' : '' },
						h(
							'div',
							{ className: 'gs-frame-head' },
							h( 'b', null, fr.function || __( '(top level)', 'goldseam' ) ),
							h( 'span', { className: 'gs-tag' }, componentLabel( fr.component ) )
						),
						h( 'code', null, fr.file + ( fr.line ? ':' + fr.line : '' ) ),
						fr.context ? sourceLines( fr ) : null
					)
				)
			),
			other && appFrames.length
				? h(
					'button',
					{
						type: 'button',
						className: 'button-link gs-link',
						'aria-expanded': showAll ? 'true' : 'false',
						onClick: () => {
							iss.detail.allFrames = ! showAll;
							renderIssueDetail();
						},
					},
					showAll
						? __( 'Show only plugin and theme code', 'goldseam' )
						: sprintf( /* translators: %d: number of hidden stack frames. */ _n( 'Show %d more frame from WordPress and libraries', 'Show %d more frames from WordPress and libraries', other, 'goldseam' ), other )
				)
				: null
		);
	}

	function sourceLines( fr ) {
		return h(
			'div',
			{ className: 'gs-code', role: 'region', 'aria-label': sprintf( /* translators: %d: line number. */ __( 'Code around line %d', 'goldseam' ), fr.line ) },
			fr.context.map( ( text, n ) => {
				const ln = fr.context_at + n;
				return h(
					'div',
					{ className: 'gs-code-line' + ( ln === fr.line ? ' is-hit' : '' ) },
					h( 'span', { className: 'gs-ln', 'aria-hidden': 'true' }, ln ),
					ln === fr.line ? h( 'span', { className: 'screen-reader-text' }, hitLabel( ln ) ) : null,
					h( 'pre', null, text )
				);
			} )
		);
	}

	function renderIssueDetail() {
		detailHost.textContent = '';
		document.body.classList.toggle( 'gs-modal-open', !! iss.detail );
		if ( ! iss.detail ) {
			return;
		}
		const data = iss.detail.data;
		const issue = data ? data.issue : null;
		const events = data ? data.events : [];
		const ev = events[ iss.sample ] || null;
		const p = ev ? ev.payload : {};
		const req = p.request || {};
		const env = p.env || {};
		const sev = issue ? LEVEL_SEV[ issue.level ] : 'low';

		const body = [];
		if ( iss.detail.error ) {
			body.push( notice( 'error', iss.detail.error ) );
		} else if ( ! issue ) {
			body.push( h( 'p', { className: 'gs-loading' }, __( 'Loading…', 'goldseam' ) ) );
		} else {
			body.push(
				h(
					'dl',
					{ className: 'gs-facts' },
					fact( __( 'Caused by', 'goldseam' ), componentLabel( issue.component ) ),
					fact( __( 'Version', 'goldseam' ), issue.last_release || __( 'Not known', 'goldseam' ) ),
					fact( __( 'Times seen', 'goldseam' ), issue.times_seen ),
					fact( __( 'First seen', 'goldseam' ), exact( issue.first_seen ) ),
					fact( __( 'Last seen', 'goldseam' ), exact( issue.last_seen ) ),
					fact( __( 'Where', 'goldseam' ), 'js' === issue.source ? __( 'Visitor\'s browser', 'goldseam' ) : __( 'Server (PHP)', 'goldseam' ) )
				)
			);
			if ( ev ) {
				body.push( h( 'h3', null, __( 'What happened', 'goldseam' ) ), h( 'p', { className: 'gs-message' }, p.message ) );
				if ( events.length > 1 ) {
					body.push(
						h(
							'div',
							{ className: 'gs-samples' },
							h( 'button', { type: 'button', className: 'button', disabled: iss.sample >= events.length - 1, onClick: () => { iss.sample++; renderIssueDetail(); } }, __( 'Older', 'goldseam' ) ),
							h(
								'span',
								{ 'aria-live': 'polite' },
								sprintf(
									/* translators: 1: sample number, 2: number of samples, 3: date. */
									__( 'Example %1$d of %2$d, %3$s', 'goldseam' ),
									iss.sample + 1,
									events.length,
									exact( ev.created_at )
								)
							),
							h( 'button', { type: 'button', className: 'button', disabled: iss.sample <= 0, onClick: () => { iss.sample--; renderIssueDetail(); } }, __( 'Newer', 'goldseam' ) )
						)
					);
				}
				body.push( h( 'h3', null, __( 'Where in the code', 'goldseam' ) ), frameList( p.frames || [] ) );
				if ( p.browser ) {
					body.push(
						h( 'h3', null, __( 'Visitor\'s browser', 'goldseam' ) ),
						h(
							'dl',
							{ className: 'gs-facts' },
							fact( __( 'Browser', 'goldseam' ), p.browser.browser || __( 'Not known', 'goldseam' ) ),
							fact( __( 'System', 'goldseam' ), p.browser.os || __( 'Not known', 'goldseam' ) ),
							fact( __( 'Device', 'goldseam' ), p.browser.device || __( 'Not known', 'goldseam' ) )
						)
					);
				}
				if ( req.path || req.type ) {
					body.push(
						h( 'h3', null, __( 'Request', 'goldseam' ) ),
						h(
							'dl',
							{ className: 'gs-facts' },
							req.path ? fact( __( 'Page', 'goldseam' ), ( req.method ? String( req.method ).toUpperCase() + ' ' : '' ) + req.path + ( req.query_keys && req.query_keys.length ? '?' + req.query_keys.join( '=…&' ) + '=…' : '' ) ) : null,
							req.type ? fact( __( 'Kind of request', 'goldseam' ), REQUEST_LABEL[ req.type ] || req.type ) : null,
							[ 'browser', 'cli', 'cron' ].includes( req.type ) ? null : fact( __( 'Visitor', 'goldseam' ), ! req.role || 'guest' === req.role ? __( 'Not logged in', 'goldseam' ) : req.role )
						)
					);
				}
				if ( env.php ) {
					body.push(
						h( 'h3', null, __( 'Site', 'goldseam' ) ),
						h(
							'dl',
							{ className: 'gs-facts' },
							fact( 'PHP', env.php ),
							fact( 'WordPress', env.wordpress ),
							env.theme ? fact( __( 'Theme', 'goldseam' ), env.theme ) : null
						)
					);
				}
			}
		}

		const foot = issue
			? h(
				'div',
				{ className: 'gs-sheet-foot' },
				actionsFor( issue.status ).map( ( [ status, label, primary ] ) =>
					h(
						'button',
						{
							type: 'button',
							id: 'gs-act-' + status,
							className: 'button' + ( primary ? ' button-primary' : '' ) + ' gs-btn',
							disabled: iss.busy,
							onClick: () => {
								iss.detail = null;
								setIssueStatus( [ Number( issue.id ) ], status );
							},
						},
						label
					)
				)
			)
			: null;

		const sheet = h(
			'div',
			{ className: 'gs-sheet', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'gs-detail-title', tabindex: '-1' },
			h(
				'div',
				{ className: 'gs-sheet-head' },
				issue
					? h(
						'span',
						{ className: 'gs-row-top' },
						h( 'span', { className: 'gs-pill gs-bg-' + sev }, LEVEL_LABEL[ issue.level ] || issue.level ),
						h( 'span', { className: 'gs-tag' }, STATUS_LABEL[ issue.status ] ),
						'1' === String( issue.regressed ) ? h( 'span', { className: 'gs-tag gs-tag-regressed' }, __( 'Came back after being resolved', 'goldseam' ) ) : null
					)
					: h( 'span' ),
				h( 'button', { type: 'button', className: 'gs-x', id: 'gs-close', 'aria-label': __( 'Close', 'goldseam' ), onClick: closeIssue }, '×' )
			),
			h( 'h2', { id: 'gs-detail-title' }, issue ? issue.title : __( 'Issue', 'goldseam' ) ),
			issue && issue.culprit ? h( 'p', { className: 'gs-rule' }, issue.culprit ) : null,
			body,
			foot
		);

		const scrim = h( 'div', {
			className: 'gs-scrim',
			onClick: ( e ) => {
				if ( e.target === scrim ) {
					closeIssue();
				}
			},
		} );
		scrim.appendChild( sheet );
		detailHost.appendChild( scrim );
		sheet.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) {
				e.stopPropagation();
				closeIssue();
			} else if ( 'Tab' === e.key ) {
				trapFocus( sheet, e );
			}
		} );
		if ( ! sheet.contains( document.activeElement ) ) {
			sheet.querySelector( '#gs-close' ).focus();
		}
	}

	function settingsView() {
		const st = iss.summary.settings;
		const check = ( id, key, label, help ) =>
			h(
				'div',
				{ className: 'gs-setting' },
				h(
					'label',
					{ for: id },
					h( 'input', { type: 'checkbox', id, checked: !! st[ key ] } ),
					' ',
					h( 'b', null, label )
				),
				h( 'p', { className: 'description' }, help )
			);
		const retention = h( 'input', { type: 'number', id: 'gs-set-retention', min: 1, max: 365, value: st.retention_days, className: 'small-text', 'aria-describedby': 'gs-set-retention-help' } );

		return h(
			'form',
			{
				className: 'gs-panel gs-settings',
				onSubmit: async ( e ) => {
					e.preventDefault();
					const days = parseInt( retention.value, 10 );
					if ( ! ( days >= 1 && days <= 365 ) ) {
						retention.setAttribute( 'aria-invalid', 'true' );
						iss.error = __( 'Keep issues for a number of days between 1 and 365.', 'goldseam' );
						renderIssues();
						document.getElementById( 'gs-set-retention' ).focus();
						return;
					}
					iss.error = '';
					try {
						iss.summary.settings = await apiFetch( {
							path: '/goldseam/v1/issues/settings',
							method: 'POST',
							data: {
								browser_errors: document.getElementById( 'gs-set-browser' ).checked,
								require_consent: document.getElementById( 'gs-set-consent' ).checked,
								include_deprecated: document.getElementById( 'gs-set-deprecated' ).checked,
								retention_days: days,
							},
						} );
						iss.saved = __( 'Settings saved.', 'goldseam' );
					} catch ( err ) {
						iss.error = errorText( err );
					}
					renderIssues();
				},
			},
			iss.saved ? notice( 'success', iss.saved ) : null,
			h( 'h2', null, __( 'What to record', 'goldseam' ) ),
			check( 'gs-set-browser', 'browser_errors', __( 'Record browser errors', 'goldseam' ), __( 'Adds a small script to every page that reports JavaScript errors from visitors\' browsers. It sends the error, the page address and the browser type. It never reads cookies or form fields, and IP addresses are not stored.', 'goldseam' ) ),
			check( 'gs-set-consent', 'require_consent', __( 'Wait for visitor consent', 'goldseam' ), __( 'Only record browser errors after a visitor allows statistics cookies in your consent banner. Needs a consent plugin that supports the WP Consent API.', 'goldseam' ) ),
			check( 'gs-set-deprecated', 'include_deprecated', __( 'Record deprecation notices', 'goldseam' ), __( 'Warnings that code uses something PHP or WordPress will remove later. Useful before an upgrade, noisy the rest of the time.', 'goldseam' ) ),
			h( 'h2', null, __( 'How long to keep issues', 'goldseam' ) ),
			h(
				'div',
				{ className: 'gs-setting' },
				h( 'label', { for: 'gs-set-retention' }, h( 'b', null, __( 'Keep issues for', 'goldseam' ) ), ' ', retention, ' ', __( 'days', 'goldseam' ) ),
				h( 'p', { className: 'description', id: 'gs-set-retention-help' }, __( 'Issues not seen for this long are deleted once a day, with their examples. Between 1 and 365 days.', 'goldseam' ) )
			),
			h( 'div', { className: 'gs-actions' }, h( 'button', { type: 'submit', id: 'gs-save-settings', className: 'button button-primary gs-btn' }, __( 'Save settings', 'goldseam' ) ) )
		);
	}

	function startIssues() {
		document.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key && iss.detail ) {
				closeIssue();
			}
		} );
		iss.tab = 'settings' === window.location.hash.replace( '#', '' ) ? 'settings' : 'issues';
		renderIssues();
		reloadIssues( false );
	}

	/* ---------- Start ---------- */

	if ( 'issues' === root.dataset.screen ) {
		startIssues();
		return;
	}

	document.addEventListener( 'keydown', ( e ) => {
		if ( 'Escape' === e.key && state.detail ) {
			closeDetail();
		}
	} );
	window.addEventListener( 'hashchange', () => {
		const v = window.location.hash.replace( '#', '' );
		if ( [ 'overview', 'findings', 'details' ].includes( v ) && v !== state.view ) {
			go( v );
		}
	} );

	const initial = window.location.hash.replace( '#', '' );
	state.view = [ 'overview', 'findings', 'details' ].includes( initial ) ? initial : 'overview';
	refresh();
}() );
