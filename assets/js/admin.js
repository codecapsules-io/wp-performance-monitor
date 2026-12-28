/**
 * Drives the metrics page: polls the live-snapshot AJAX endpoint for the
 * "now" panels, and the history endpoint for the time-range chart. No
 * framework/templating dependency beyond the bundled Chart.js — DOM updates
 * are done directly via textContent (never innerHTML with server data) to
 * keep this simple to audit.
 */
( function () {
	'use strict';

	if ( typeof window.ccwpAdmin === 'undefined' ) {
		return;
	}

	var cfg = window.ccwpAdmin;
	var state = {
		range: cfg.defaultRange,
		chart: null,
		liveTimer: null,
		// Last live snapshot's cron-trigger state, so the chart's gap notice can
		// say WHY history is missing rather than only that it might be.
		cronTrigger: null,
	};

	function ccwpFetch( action, params ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		Object.keys( params || {} ).forEach( function ( key ) {
			body.append( key, params[ key ] );
		} );

		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( res ) {
				return res.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					var message = json && json.data && json.data.message ? json.data.message : 'Request failed';
					throw new Error( message );
				}
				return json.data;
			} );
	}

	function q( selector, root ) {
		return ( root || document ).querySelector( selector );
	}

	function qAll( selector, root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( selector ) );
	}

	function setField( root, field, text ) {
		var el = root.querySelector( '[data-field="' + field + '"]' );
		if ( el ) {
			el.textContent = text;
		}
	}

	function formatMs( ms ) {
		return null === ms || undefined === ms ? '—' : ms + ' ms';
	}

	function formatBytes( bytes ) {
		if ( null === bytes || undefined === bytes ) {
			return '—';
		}
		if ( bytes >= 1024 * 1024 ) {
			return ( bytes / ( 1024 * 1024 ) ).toFixed( 1 ) + ' MB';
		}
		if ( bytes >= 1024 ) {
			return ( bytes / 1024 ).toFixed( 1 ) + ' KB';
		}
		return bytes + ' B';
	}

	function formatDuration( seconds ) {
		if ( ! seconds ) {
			return '—';
		}
		var d = Math.floor( seconds / 86400 );
		var h = Math.floor( ( seconds % 86400 ) / 3600 );
		var m = Math.floor( ( seconds % 3600 ) / 60 );
		if ( d > 0 ) {
			return d + 'd ' + h + 'h';
		}
		if ( h > 0 ) {
			return h + 'h ' + m + 'm';
		}
		return m + 'm';
	}

	function formatNumber( n ) {
		return null === n || undefined === n ? '—' : Number( n ).toLocaleString();
	}

	var HEALTH_ICONS = {
		healthy: 'dashicons-yes-alt',
		warning: 'dashicons-warning',
		critical: 'dashicons-dismiss',
	};

	function renderHealthBanner( data ) {
		var banner = document.getElementById( 'ccwp-health-banner' );
		if ( ! banner ) {
			return;
		}
		var status = data.health.status;
		banner.className = 'ccwp-card ccwp-health-banner ccwp-health-banner--' + status;

		var icon = banner.querySelector( '.ccwp-health-banner__icon' );
		icon.className = 'ccwp-health-banner__icon dashicons ' + ( HEALTH_ICONS[ status ] || 'dashicons-info-outline' );

		setField( banner, 'overall-status', data.health.label );
		q( '.ccwp-health-banner__message', banner ).textContent = data.health.message;
		setField( banner, 'uptime', formatDuration( data.stats.uptime_seconds ) );
		setField( banner, 'requests-served', formatNumber( data.stats.requests_served ) );
	}

	function tilePillClass( level ) {
		return level ? ' ccwp-stat-tile__pill--' + level : '';
	}

	function renderStatTiles( data ) {
		var stats = data.stats;

		// The denominator is the pool's CEILING (pm.max_children), not how many
		// workers happen to be spawned. PHP-FPM runs pm=dynamic, so the spawned
		// count tracks current demand — dividing by it meant an idle site with
		// 3 of 3 spawned workers busy reported 100% and "At capacity".
		var busyTile = q( '[data-tile="workers-busy"]' );
		if ( busyTile ) {
			var ceiling = stats.workers_max || stats.workers_spawned || stats.workers_total;
			var busyRatio = ceiling ? stats.workers_busy / ceiling : null;
			var busyLevel = null === busyRatio ? '' : ( busyRatio >= 1 ? 'critical' : ( busyRatio >= 0.8 ? 'warning' : 'good' ) );
			setField( busyTile, 'value', formatNumber( stats.workers_busy ) + ' / ' + formatNumber( ceiling ) );
			if ( stats.workers_max && stats.workers_spawned && stats.workers_spawned < stats.workers_max ) {
				setField( busyTile, 'sub', formatNumber( stats.workers_spawned ) + ' running, more start on demand' );
			} else {
				setField( busyTile, 'sub', formatNumber( stats.workers_idle ) + ' free' );
			}
			var pill = busyTile.querySelector( '[data-field="pill"]' );
			pill.textContent = busyLevel === 'good' ? 'GOOD' : ( busyLevel === 'warning' ? 'BUSY' : ( busyLevel === 'critical' ? 'FULL' : '—' ) );
			pill.className = 'ccwp-stat-tile__pill' + tilePillClass( busyLevel );
		}

		var buildTile = q( '[data-tile="build-time"]' );
		if ( buildTile ) {
			var buildLevel = null === stats.avg_build_ms ? '' : ( stats.avg_build_ms <= data.comfort_zone_ms ? 'good' : 'warning' );
			setField( buildTile, 'value', formatMs( stats.avg_build_ms ) );
			setField( buildTile, 'sub', 'comfort zone < ' + data.comfort_zone_ms + ' ms' );
			var buildPill = buildTile.querySelector( '[data-field="pill"]' );
			buildPill.textContent = buildLevel === 'good' ? 'FAST' : ( buildLevel === 'warning' ? 'SLOW' : '—' );
			buildPill.className = 'ccwp-stat-tile__pill' + tilePillClass( buildLevel );
		}

		// Replaces the old "Visitors waiting" (listen queue) tile. nginx caps
		// concurrent PHP requests and sheds past the cap rather than queueing,
		// so the queue is ~0 by design and headroom is the real signal.
		var inflightTile = q( '[data-tile="inflight"]' );
		if ( inflightTile ) {
			var inflightPill = inflightTile.querySelector( '[data-field="pill"]' );
			if ( stats.max_inflight && null !== stats.inflight && undefined !== stats.inflight ) {
				var inflightRatio = stats.inflight / stats.max_inflight;
				var inflightLevel = inflightRatio >= 1 ? 'critical' : ( inflightRatio >= 0.8 ? 'warning' : 'good' );
				setField( inflightTile, 'value', formatNumber( stats.inflight ) + ' / ' + formatNumber( stats.max_inflight ) );
				setField( inflightTile, 'sub', formatNumber( Math.max( 0, stats.max_inflight - stats.inflight ) ) + ' slots free before visitors are turned away' );
				inflightPill.textContent = inflightLevel === 'good' ? 'ROOM' : ( inflightLevel === 'warning' ? 'TIGHT' : 'SHEDDING' );
				inflightPill.className = 'ccwp-stat-tile__pill' + tilePillClass( inflightLevel );
			} else {
				// No sizing available (not a Code Capsules capsule): fall back to
				// the raw queue rather than showing a limit we cannot know.
				setField( inflightTile, 'value', formatNumber( stats.inflight ) );
				setField( inflightTile, 'sub', 'admission limit unknown on this host' );
				inflightPill.textContent = '—';
				inflightPill.className = 'ccwp-stat-tile__pill';
			}
		}

		var trafficTile = q( '[data-tile="traffic"]' );
		if ( trafficTile ) {
			var trafficPill = trafficTile.querySelector( '[data-field="pill"]' );
			var rates = data.rates;
			if ( rates && null !== rates.requests_per_second ) {
				setField( trafficTile, 'value', rates.requests_per_second + ' /s' );
				if ( null !== rates.offload_ratio && undefined !== rates.offload_ratio ) {
					var offloadPct = Math.round( rates.offload_ratio * 100 );
					setField( trafficTile, 'sub', 'about ' + offloadPct + '% served without PHP' );
					trafficPill.textContent = offloadPct >= 50 ? 'CACHED' : 'PHP-HEAVY';
					trafficPill.className = 'ccwp-stat-tile__pill' + tilePillClass( offloadPct >= 50 ? 'good' : 'warning' );
				} else {
					setField( trafficTile, 'sub', 'requests per second, all types' );
					trafficPill.textContent = '—';
					trafficPill.className = 'ccwp-stat-tile__pill';
				}
			} else {
				setField( trafficTile, 'value', '—' );
				setField( trafficTile, 'sub', 'needs two history samples a minute apart' );
				trafficPill.textContent = '—';
				trafficPill.className = 'ccwp-stat-tile__pill';
			}
		}

		var memTile = q( '[data-tile="memory"]' );
		if ( memTile ) {
			setField( memTile, 'value', formatBytes( stats.avg_memory_bytes ) );
			setField( memTile, 'sub', 'average per completed request' );
		}
	}

	function renderWorkerGrid( data ) {
		var grid = document.getElementById( 'ccwp-worker-grid' );
		if ( ! grid ) {
			return;
		}

		// Spell out the spawned-vs-ceiling distinction in words, because the
		// grid only has a tile per spawned worker and that count moves around.
		var summary = q( '[data-field="pool-summary"]' );
		if ( summary ) {
			var st = data.stats;
			if ( st.workers_max ) {
				summary.textContent = st.workers_busy + ' busy · ' + st.workers_spawned +
					' running · ceiling ' + st.workers_max +
					( st.workers_spawned < st.workers_max ? ' (more start automatically when traffic needs them)' : '' );
			} else {
				summary.textContent = st.workers_busy + ' busy of ' + st.workers_spawned + ' running';
			}
		}

		grid.innerHTML = '';

		if ( ! data.workers.length ) {
			var msg = document.createElement( 'p' );
			msg.className = 'ccwp-placeholder';
			msg.textContent = 'Per-worker detail is unavailable right now.';
			grid.appendChild( msg );
			return;
		}

		data.workers.forEach( function ( worker, index ) {
			var tile = document.createElement( 'div' );
			var isRunning = 'running' === String( worker.state ).toLowerCase();
			tile.className = 'ccwp-worker-tile' + ( isRunning ? ' ccwp-worker-tile--running' : '' );

			var idEl = document.createElement( 'span' );
			idEl.className = 'ccwp-worker-tile__id';
			idEl.textContent = 'worker-' + index;
			tile.appendChild( idEl );

			var stateEl = document.createElement( 'span' );
			stateEl.className = 'ccwp-worker-tile__state';
			stateEl.textContent = worker.state || 'Unknown';
			tile.appendChild( stateEl );

			var metaEl = document.createElement( 'span' );
			metaEl.className = 'ccwp-worker-tile__meta';
			var lastBuild = worker.requests > 0 ? formatMs( Math.round( worker.request_duration_us / 1000 ) ) : ( isRunning ? 'now' : '—' );
			metaEl.textContent = lastBuild + ' · ' + formatBytes( worker.last_request_memory );
			tile.appendChild( metaEl );

			grid.appendChild( tile );
		} );
	}

	function renderPeakStrip( peak ) {
		var strip = document.getElementById( 'ccwp-peak-strip' );
		if ( ! strip ) {
			return;
		}
		// Compare the peak against the ceiling, not against however many workers
		// happened to be spawned at that instant — the latter is true almost
		// every day and made this strip meaningless.
		var ceiling = peak && ( peak.workers_max || peak.workers_total );
		var saturated = peak && ceiling && Number( peak.workers_busy ) >= Number( ceiling );
		if ( ! saturated ) {
			strip.hidden = true;
			return;
		}
		strip.hidden = false;
		setField( strip, 'peak-summary', 'Peak today: ' + peak.workers_busy + ' / ' + ceiling + ' workers busy.' );
		setField( strip, 'peak-detail', 'Your pool reached its ceiling at least once today. Past that point new visitors are turned away rather than queued, so if this happens often it is worth scaling up.' );
	}

	function renderFlowDiagram( data ) {
		var flow = document.getElementById( 'ccwp-flow' );
		if ( ! flow ) {
			return;
		}
		var stats = data.stats;

		// Page cache stage.
		var cacheNote = 'answered without PHP';
		var cacheValue = '—';
		if ( data.page_cache && data.page_cache.available && ! data.page_cache.enabled ) {
			cacheValue = 'off';
			cacheNote = 'every visitor reaches PHP';
		} else if ( data.rates && null !== data.rates.offload_ratio && undefined !== data.rates.offload_ratio ) {
			cacheValue = '~' + Math.round( data.rates.offload_ratio * 100 ) + '%';
		}
		setField( flow, 'cache-value', cacheValue );
		setField( flow, 'cache-note', cacheNote );

		// Admission stage.
		if ( stats.max_inflight && null !== stats.inflight && undefined !== stats.inflight ) {
			setField( flow, 'admission-value', formatNumber( stats.inflight ) + ' / ' + formatNumber( stats.max_inflight ) );
			setField( flow, 'admission-note', 'PHP requests in flight' );
		} else {
			setField( flow, 'admission-value', formatNumber( stats.inflight ) );
			setField( flow, 'admission-note', 'PHP requests in flight' );
		}

		setField( flow, 'build-value', formatMs( stats.avg_build_ms ) );

		// Only disclose the approximation when an approximate number is shown.
		var footnote = document.getElementById( 'ccwp-flow-footnote' );
		if ( footnote ) {
			var approximate = data.rates && null !== data.rates.offload_ratio && undefined !== data.rates.offload_ratio;
			footnote.hidden = ! approximate;
			if ( approximate ) {
				footnote.textContent = 'The page cache share is approximate: it compares how many requests the web server handled with how many reached PHP, which also counts static files, and includes this plugin\'s own polling.';
			}
		}
	}

	function renderCapacity( data ) {
		var card = document.getElementById( 'ccwp-capacity' );
		if ( ! card ) {
			return;
		}
		var cap = data.capacity;
		if ( ! cap ) {
			card.hidden = true;
			return;
		}
		card.hidden = false;

		setField( card, 'capacity-max-workers', formatNumber( cap.max_workers ) + ' workers' );
		setField( card, 'capacity-max-inflight', formatNumber( cap.max_inflight ) + ' requests' );

		var size = [];
		if ( cap.memory_mb ) {
			size.push( cap.memory_mb >= 1024 ? ( cap.memory_mb / 1024 ).toFixed( 1 ) + ' GB' : cap.memory_mb + ' MB' );
		}
		if ( cap.cpu_millicores ) {
			size.push( ( cap.cpu_millicores / 1000 ).toFixed( 2 ).replace( /\.?0+$/, '' ) + ' CPU' );
		}
		setField( card, 'capacity-size', size.length ? size.join( ' · ' ) : '—' );

		var cache = data.page_cache;
		if ( cache && cache.available ) {
			setField( card, 'capacity-cache', cache.enabled ? 'On (' + cache.ttl + 's)' : 'Off' );
		} else {
			setField( card, 'capacity-cache', '—' );
		}

		var constraintBox = document.getElementById( 'ccwp-capacity-constraint' );
		if ( ! constraintBox ) {
			return;
		}
		if ( ! cap.constraint_text ) {
			constraintBox.hidden = true;
			return;
		}
		constraintBox.hidden = false;

		var headlines = {
			cpu: 'CPU is your limit.',
			memory: 'Memory is your limit.',
			both: 'CPU and memory limit you equally.',
			floor: 'You are on the minimum worker pool.',
		};
		setField( constraintBox, 'constraint-headline', headlines[ cap.constraint ] || '' );
		setField( constraintBox, 'constraint-text', cap.constraint_text );
	}

	function renderWorkerTable( data ) {
		var body = document.getElementById( 'ccwp-worker-table-body' );
		var emptyNotice = document.getElementById( 'ccwp-worker-table-empty-notice' );
		if ( ! body ) {
			return;
		}
		body.innerHTML = '';

		if ( ! data.workers.length ) {
			if ( emptyNotice ) {
				emptyNotice.hidden = false;
			}
			return;
		}
		if ( emptyNotice ) {
			emptyNotice.hidden = true;
		}

		data.workers.forEach( function ( worker, index ) {
			var row = document.createElement( 'tr' );

			[
				'worker-' + index,
				worker.state || 'Unknown',
				worker.requests > 0 ? formatMs( Math.round( worker.request_duration_us / 1000 ) ) : '—',
				formatBytes( worker.last_request_memory ),
				formatNumber( worker.requests ),
				worker.request_uri || '—',
			].forEach( function ( value ) {
				var cell = document.createElement( 'td' );
				cell.textContent = value;
				row.appendChild( cell );
			} );

			body.appendChild( row );
		} );
	}

	function renderInsights( data ) {
		var list = document.getElementById( 'ccwp-insights' );
		if ( ! list ) {
			return;
		}
		list.innerHTML = '';

		var iconMap = { good: 'dashicons-yes', warning: 'dashicons-warning', critical: 'dashicons-dismiss' };

		data.health.insights.forEach( function ( insight ) {
			var li = document.createElement( 'li' );
			li.className = 'ccwp-insight--' + insight.level;

			var icon = document.createElement( 'span' );
			icon.className = 'dashicons ' + ( iconMap[ insight.level ] || 'dashicons-info-outline' );
			icon.setAttribute( 'aria-hidden', 'true' );
			li.appendChild( icon );

			var text = document.createElement( 'span' );
			text.textContent = insight.text;
			li.appendChild( text );

			list.appendChild( li );
		} );
	}

	function renderLive( data ) {
		renderHealthBanner( data );
		renderStatTiles( data );
		renderWorkerGrid( data );
		renderCapacity( data );
		renderFlowDiagram( data );
		renderWorkerTable( data );
		renderInsights( data );

		state.cronTrigger = data.cron_trigger || null;

		var app = document.getElementById( 'ccwp-app' );
		if ( app ) {
			app.dataset.ccwpStatus = 'ready';
		}
	}

	function fetchLive() {
		ccwpFetch( 'ccwp_live_snapshot', {} ).then( renderLive ).catch( function () {
			// Transient failure on a reachable host — leave the last good
			// render in place rather than tearing down the UI; the next
			// poll will retry.
		} );
	}

	function buildChart( rows ) {
		var canvas = document.getElementById( 'ccwp-build-time-chart' );
		if ( ! canvas || typeof window.Chart === 'undefined' ) {
			return;
		}

		var labels = rows.map( function ( row ) {
			var d = new Date( row.sampled_at * 1000 );
			return d.getHours().toString().padStart( 2, '0' ) + ':' + d.getMinutes().toString().padStart( 2, '0' );
		} );
		var avgValues = rows.map( function ( row ) {
			return null === row.avg_build_ms ? null : Number( row.avg_build_ms );
		} );
		var comfortLine = rows.map( function () {
			return cfg.comfortZoneMs;
		} );

		if ( state.chart ) {
			state.chart.destroy();
		}

		state.chart = new window.Chart( canvas.getContext( '2d' ), {
			type: 'line',
			data: {
				labels: labels,
				datasets: [
					{
						label: 'Comfort zone',
						data: comfortLine,
						fill: 'start',
						backgroundColor: 'rgba(25,135,84,0.08)',
						borderColor: 'transparent',
						pointRadius: 0,
						order: 2,
					},
					{
						label: 'Avg page build time (ms)',
						data: avgValues,
						borderColor: '#2b57f4',
						backgroundColor: 'rgba(43,87,244,0.12)',
						fill: false,
						tension: 0.3,
						pointRadius: 0,
						order: 1,
					},
				],
			},
			options: {
				responsive: true,
				maintainAspectRatio: false,
				scales: {
					y: { beginAtZero: true },
				},
				plugins: {
					legend: { display: false },
				},
			},
		} );
	}

	function renderChartStats( rows ) {
		var el = document.querySelector( '[data-field="chart-stats"]' );
		if ( ! el ) {
			return;
		}
		var avgs = rows.map( function ( r ) { return r.avg_build_ms; } ).filter( function ( v ) { return null !== v; } );
		var maxes = rows.map( function ( r ) { return r.max_build_ms; } ).filter( function ( v ) { return null !== v; } );
		if ( ! avgs.length ) {
			el.textContent = 'No history yet for this range.';
			return;
		}
		var avg = ( avgs.reduce( function ( a, b ) { return a + Number( b ); }, 0 ) / avgs.length ).toFixed( 1 );
		var max = maxes.length ? Math.max.apply( null, maxes.map( Number ) ).toFixed( 1 ) : '—';
		el.textContent = 'avg ' + avg + ' ms · max ' + max + ' ms';
	}

	function renderGapNotice( freshness ) {
		var notice = document.getElementById( 'ccwp-chart-gap-notice' );
		if ( ! notice ) {
			return;
		}
		var stale = ! freshness.has_data || ( Math.floor( Date.now() / 1000 ) - freshness.latest_sample_at ) > 180;
		notice.hidden = ! stale;

		var detail = '';
		var cron = state.cronTrigger;
		if ( stale && cron ) {
			if ( ! cron.enabled ) {
				detail = ' This capsule has its internal WP-Cron trigger switched off (WP_CRON_TRIGGER_ENABLED), which is why samples stop between admin visits.';
			} else if ( ! cron.last_run ) {
				detail = ' The capsule\'s internal WP-Cron trigger is on but has not completed a run yet.';
			} else {
				var minutes = Math.floor( ( Math.floor( Date.now() / 1000 ) - cron.last_run ) / 60 );
				if ( minutes > 5 ) {
					detail = ' The capsule\'s internal WP-Cron trigger last completed a run ' + minutes + ' minutes ago.';
				}
			}
		}
		setField( notice, 'gap-cron-detail', detail );
	}

	function fetchHistory( range ) {
		ccwpFetch( 'ccwp_history_range', { range: range } ).then( function ( data ) {
			buildChart( data.rows );
			renderChartStats( data.rows );
			renderGapNotice( data.freshness );
			renderPeakStrip( data.peak );
		} );
	}

	function initTabs() {
		var tabs = qAll( '.ccwp-tabs__tab' );
		tabs.forEach( function ( tab ) {
			if ( tab.dataset.range === state.range ) {
				tab.classList.add( 'is-active' );
			}
			tab.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				tabs.forEach( function ( t ) { t.classList.remove( 'is-active' ); } );
				tab.classList.add( 'is-active' );
				state.range = tab.dataset.range;
				fetchHistory( state.range );
			} );
		} );
	}

	function initRetry() {
		var btn = document.getElementById( 'ccwp-retry-connection' );
		if ( ! btn ) {
			return;
		}
		btn.addEventListener( 'click', function () {
			btn.disabled = true;
			var originalText = btn.textContent;
			btn.textContent = cfg.strings.loading;
			ccwpFetch( 'ccwp_retry_connection', {} ).then( function ( data ) {
				if ( data.reachable ) {
					window.location.reload();
					return;
				}
				btn.disabled = false;
				btn.textContent = originalText;
			} ).catch( function () {
				btn.disabled = false;
				btn.textContent = originalText;
			} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		initRetry();

		if ( ! document.getElementById( 'ccwp-app' ) ) {
			return;
		}

		initTabs();
		fetchLive();
		fetchHistory( state.range );

		state.liveTimer = window.setInterval( fetchLive, cfg.liveRefreshMs );
	} );
} )();
