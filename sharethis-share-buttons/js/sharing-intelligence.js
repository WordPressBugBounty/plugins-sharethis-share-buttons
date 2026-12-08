/**
 * Sharing Intelligence dashboard.
 *
 * Renders the last 30 days of sharing analytics, mirroring the Overview tab of
 * Sharing Intelligence on platform.sharethis.com. No dependencies: the charts
 * are plain SVG. Loaded on the Sharing Intelligence page only.
 *
 * @package ShareThisShareButtons
 */

/* exported SharingIntelligence */
var SharingIntelligence = ( function() {
	'use strict';

	var MONTHS = [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ];
	var BAR_COLOR = '#4f7a00';
	var AVG_COLOR = '#8c9392';
	var FALLBACK_COLOR = '#646970';
	var TOP_URLS_CAP = 100;

	var config = {};
	var data = null;
	var root = null;
	var state = { event: 'share', channel: null };

	/* ---------- helpers ---------- */

	function esc( value ) {
		return String( null === value || undefined === value ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function num( value ) {
		return Number( value || 0 ).toLocaleString();
	}

	function label( channel ) {
		if ( ! channel ) {
			return '';
		}

		return config.labels[ channel ] || channel.charAt( 0 ).toUpperCase() + channel.slice( 1 );
	}

	function color( channel ) {
		return config.colors[ channel ] || FALLBACK_COLOR;
	}

	function day( yyyymmdd ) {
		return MONTHS[ Number( yyyymmdd.slice( 4, 6 ) ) - 1 ] + ' ' + Number( yyyymmdd.slice( 6, 8 ) );
	}

	function longDay( yyyymmdd ) {
		return day( yyyymmdd ) + ', ' + yyyymmdd.slice( 0, 4 );
	}

	// Every date of the range, so days without activity plot as zero.
	function dates( range ) {
		var out = [];
		var d = new Date( Date.UTC( +range.start.slice( 0, 4 ), +range.start.slice( 4, 6 ) - 1, +range.start.slice( 6, 8 ) ) );
		var end = range.end;
		var key;

		for ( var i = 0; i < 400; i++ ) {
			key = d.toISOString().slice( 0, 10 ).replace( /-/g, '' );
			if ( key > end ) {
				break;
			}
			out.push( key );
			d.setUTCDate( d.getUTCDate() + 1 );
		}

		return out;
	}

	// Daily counts of an event, for one channel or all of them.
	function series( counts, event, channel, days ) {
		return days.map( function( date ) {
			var daily = counts && counts[ date ] && counts[ date ][ event ];

			if ( ! daily ) {
				return 0;
			}

			if ( channel ) {
				return daily[ channel ] || 0;
			}

			return Object.keys( daily ).reduce( function( sum, c ) {
				return sum + daily[ c ];
			}, 0 );
		} );
	}

	// Per-channel totals, high to low, with share of the total.
	function breakdown( counts, event ) {
		var sums = {};
		var total = 0;

		Object.keys( counts || {} ).forEach( function( date ) {
			var daily = counts[ date ][ event ] || {};

			Object.keys( daily ).forEach( function( channel ) {
				sums[ channel ] = ( sums[ channel ] || 0 ) + daily[ channel ];
				total += daily[ channel ];
			} );
		} );

		return Object.keys( sums )
			.map( function( channel ) {
				return { channel: channel, value: sums[ channel ], percent: total ? sums[ channel ] / total * 100 : 0 };
			} )
			.filter( function( row ) {
				return 0 < row.value;
			} )
			.sort( function( a, b ) {
				return b.value - a.value;
			} );
	}

	function total( counts, event ) {
		return breakdown( counts, event ).reduce( function( sum, row ) {
			return sum + row.value;
		}, 0 );
	}

	// Signed percent change, one decimal. Null without a baseline.
	function delta( current, previous ) {
		if ( ! previous ) {
			return null;
		}

		return Math.round( ( current - previous ) / previous * 1000 ) / 10;
	}

	// Trailing two-day average, as on platform.sharethis.com.
	function movingAverage( values ) {
		return values.map( function( value, i ) {
			return 0 === i ? value : Math.round( ( value + values[ i - 1 ] ) / 2 );
		} );
	}

	// Axis maximum with four whole-number ticks.
	function niceMax( value ) {
		var step = value / 4;
		var exp, base;

		if ( 1 >= step ) {
			return 4;
		}

		exp = Math.pow( 10, Math.floor( Math.log( step ) / Math.LN10 ) );
		base = step / exp;

		return ( 1 >= base ? 1 : 2 >= base ? 2 : 2.5 >= base && 10 <= exp ? 2.5 : 5 >= base ? 5 : 10 ) * exp * 4;
	}

	/* ---------- card notes (templated, as on platform) ---------- */

	function cardNotes( m ) {
		var shareDelta = delta( m.shares, m.prevShares );
		var clickDelta = delta( m.clicks, m.prevClicks );
		var peak = null;
		var momentum, referral, content, channel, topTitle;

		m.shareSeries.forEach( function( value, i ) {
			if ( 0 < value && ( ! peak || value > peak.value ) ) {
				peak = { value: value, date: m.days[ i ] };
			}
		} );

		if ( peak && null !== shareDelta && 0 < shareDelta ) {
			momentum = 'Daily activity peaked on ' + day( peak.date ) + ', up ' + shareDelta + '% versus the prior period.';
		} else if ( peak && null !== shareDelta && 0 > shareDelta ) {
			momentum = 'Activity peaked on ' + day( peak.date ) + ', though shares are down ' + Math.abs( shareDelta ) + '% versus the prior period.';
		} else if ( peak && m.shareChannels.length ) {
			momentum = 'Daily activity peaked on ' + day( peak.date ) + ', led by ' + label( m.shareChannels[ 0 ].channel ) + ' sharing.';
		} else {
			momentum = 'No share events were recorded in this range.';
		}

		if ( 2 <= m.clickChannels.length ) {
			referral = label( m.clickChannels[ 0 ].channel ) + ' and ' + label( m.clickChannels[ 1 ].channel ) + ' account for most referral visits.';
		} else if ( 1 === m.clickChannels.length ) {
			referral = label( m.clickChannels[ 0 ].channel ) + ' drives most of your referral visits.';
		} else {
			referral = 'No visits from shared links were recorded in this range.';
		}

		if ( null !== clickDelta && m.clickChannels.length ) {
			referral += ' Visits are ' + ( 0 <= clickDelta ? 'up ' : 'down ' ) + Math.abs( clickDelta ) + '% versus the prior period.';
		}

		topTitle = m.pages.top.length ? ( m.pages.top[ 0 ].title || m.pages.top[ 0 ].url ) : '';
		if ( 42 < topTitle.length ) {
			topTitle = topTitle.slice( 0, 41 ) + '…';
		}

		if ( topTitle ) {
			content = 'Top content is concentrated in “' + topTitle + '” and related pages.';
		} else if ( m.pages.count ) {
			content = 'Shares are spread across ' + num( m.pages.count ) + ' unique pages.';
		} else {
			content = 'No shared pages were recorded in this range.';
		}

		if ( 3 <= m.shareChannels.length ) {
			channel = label( m.shareChannels[ 0 ].channel ) + ' leads, while ' + label( m.shareChannels[ 1 ].channel ) + ' and ' + label( m.shareChannels[ 2 ].channel ) + ' add meaningful reach.';
		} else if ( 2 === m.shareChannels.length ) {
			channel = label( m.shareChannels[ 0 ].channel ) + ' leads at ' + Math.round( m.shareChannels[ 0 ].percent ) + '%, with ' + label( m.shareChannels[ 1 ].channel ) + ' close behind.';
		} else if ( 1 === m.shareChannels.length ) {
			channel = label( m.shareChannels[ 0 ].channel ) + ' accounts for all share activity.';
		} else {
			channel = 'No leading channel yet.';
		}

		return {
			shares: momentum,
			referrals: referral,
			pages: content,
			channel: channel,
		};
	}

	/* ---------- pieces ---------- */

	function deltaBadge( value ) {
		if ( null === value ) {
			return '';
		}

		if ( 0 === value ) {
			return '<span class="st-si-delta">0%</span>';
		}

		return '<span class="st-si-delta ' + ( 0 > value ? 'is-down' : 'is-up' ) + '">' +
			'<span aria-hidden="true">' + ( 0 > value ? '▼' : '▲' ) + '</span> ' +
			( 0 < value ? '+' : '' ) + value + '%</span>';
	}

	function chip( channel ) {
		return '<span class="st-si-chip"><span class="st-si-dot" style="background:' + esc( color( channel ) ) + '"></span>' + esc( label( channel ) ) + '</span>';
	}

	function card( title, value, change, caption, note, footer ) {
		return '<section class="st-si-card st-si-stat">' +
			'<h2 class="st-si-stat-label">' + esc( title ) + '</h2>' +
			'<p class="st-si-stat-value">' + value + '</p>' +
			'<p class="st-si-stat-caption">' + change + ' <span>' + esc( caption ) + '</span></p>' +
			'<p class="st-si-note">' + esc( note ) + '</p>' +
			( footer ? '<div class="st-si-stat-footer">' + footer + '</div>' : '' ) +
			'</section>';
	}

	// Current vs previous period, each normalized to the taller of the two.
	function sparkline( current, previous ) {
		var w = 240;
		var h = 40;
		var max = Math.max.apply( null, current.concat( previous, [ 1 ] ) );
		var line = function( values ) {
			return values.map( function( v, i ) {
				return ( i / Math.max( values.length - 1, 1 ) * w ).toFixed( 1 ) + ',' + ( h - 2 - v / max * ( h - 4 ) ).toFixed( 1 );
			} ).join( ' ' );
		};

		return '<svg class="st-si-spark" viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" role="img" aria-label="Daily share events, this period compared with the previous period">' +
			'<polyline points="' + line( previous ) + '" fill="none" stroke="' + AVG_COLOR + '" stroke-width="2" stroke-dasharray="4 3" vector-effect="non-scaling-stroke"/>' +
			'<polyline points="' + line( current ) + '" fill="none" stroke="' + BAR_COLOR + '" stroke-width="2" vector-effect="non-scaling-stroke"/>' +
			'</svg>' +
			'<p class="st-si-legend"><span class="st-si-key"></span>Current <span class="st-si-key is-dashed"></span>Previous period</p>';
	}

	function scorecards( m ) {
		var leader = m.shareChannels[ 0 ];
		var pagesSaturated = m.pages.count >= TOP_URLS_CAP || m.pages.previousCount >= TOP_URLS_CAP;
		var topPages = m.pages.top.slice( 0, 2 ).map( function( p ) {
			return esc( p.title || p.url );
		} ).filter( Boolean );
		var notes = cardNotes( m );

		return '<div class="st-si-grid st-si-grid-4">' +
			card(
				'Share Events',
				num( m.shares ),
				deltaBadge( delta( m.shares, m.prevShares ) ),
				'vs. prior period',
				notes.shares,
				1 < m.days.length ? sparkline( m.shareSeries, series( data.previous, 'share', null, dates( data.previousRange ) ) ) : ''
			) +
			card(
				'Referral Visits',
				num( m.clicks ),
				deltaBadge( delta( m.clicks, m.prevClicks ) ),
				'from shared links',
				notes.referrals,
				m.clickChannels.length ? '<p class="st-si-mini">Top sources</p>' + m.clickChannels.slice( 0, 2 ).map( function( c ) {
					return chip( c.channel );
				} ).join( '' ) : ''
			) +
			card(
				'Shared URLs',
				num( m.pages.count ) + ( m.pages.count >= TOP_URLS_CAP ? '+' : '' ),
				pagesSaturated ? '' : deltaBadge( delta( m.pages.count, m.pages.previousCount ) ),
				'unique pages',
				notes.pages,
				topPages.length ? '<p class="st-si-mini">Top content</p><p class="st-si-top-content">' + topPages.join( ' · ' ) + '</p>' : ''
			) +
			card(
				'Top Channel',
				leader ? '<span class="st-si-dot is-large" style="background:' + esc( color( leader.channel ) ) + '"></span>' + esc( label( leader.channel ) ) : '—',
				'',
				'of share events',
				notes.channel,
				leader ? '<div class="st-si-meter" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + Math.round( leader.percent ) + '" aria-label="Share of events">' +
					'<span style="width:' + leader.percent.toFixed( 1 ) + '%;background:' + esc( color( leader.channel ) ) + '"></span></div>' +
					'<p class="st-si-mini">' + Math.round( leader.percent ) + '% of share events</p>' : ''
			) +
			'</div>';
	}

	function chartSvg( days, values, barColor, name ) {
		var width = Math.max( 320, root.querySelector( '.st-si-plot' ).clientWidth );
		var height = 260;
		var m = { top: 12, right: 8, bottom: 26, left: 44 };
		var pw = width - m.left - m.right;
		var ph = height - m.top - m.bottom;
		var avg = movingAverage( values );
		var max = niceMax( Math.max.apply( null, values.concat( avg, [ 0 ] ) ) );
		var band = pw / days.length;
		var barW = Math.max( 2, band - 2 );
		var y = function( v ) {
			return m.top + ph - v / max * ph;
		};
		var out = '<svg width="' + width + '" height="' + height + '" role="img" aria-label="' + esc( name ) + ' by day. The data table below lists each value.">';
		var i, x, v, top, r, every;

		// Recessive grid.
		for ( i = 0; 4 >= i; i++ ) {
			v = max / 4 * i;
			out += '<line class="st-si-grid-line" x1="' + m.left + '" x2="' + ( width - m.right ) + '" y1="' + y( v ) + '" y2="' + y( v ) + '"/>' +
				'<text class="st-si-axis" x="' + ( m.left - 8 ) + '" y="' + ( y( v ) + 4 ) + '" text-anchor="end">' + num( v ) + '</text>';
		}

		// Bars, rounded at the data end only.
		for ( i = 0; i < days.length; i++ ) {
			v = values[ i ];
			if ( ! v ) {
				continue;
			}
			x = m.left + i * band + ( band - barW ) / 2;
			top = y( v );
			r = Math.min( 4, barW / 2, m.top + ph - top );
			out += '<path class="st-si-bar" data-i="' + i + '" fill="' + esc( barColor ) + '" d="M' + x + ',' + ( m.top + ph ) +
				'V' + ( top + r ) + 'Q' + x + ',' + top + ' ' + ( x + r ) + ',' + top +
				'H' + ( x + barW - r ) + 'Q' + ( x + barW ) + ',' + top + ' ' + ( x + barW ) + ',' + ( top + r ) +
				'V' + ( m.top + ph ) + 'Z"/>';
		}

		// Trending average.
		out += '<polyline fill="none" stroke="' + AVG_COLOR + '" stroke-width="2" stroke-dasharray="4 4" points="' +
			avg.map( function( a, j ) {
				return ( m.left + j * band + band / 2 ).toFixed( 1 ) + ',' + y( a ).toFixed( 1 );
			} ).join( ' ' ) + '"/>';

		// X labels, about weekly.
		every = Math.ceil( days.length / Math.max( 2, Math.floor( pw / 64 ) ) );
		for ( i = 0; i < days.length; i += every ) {
			out += '<text class="st-si-axis" x="' + ( m.left + i * band + band / 2 ) + '" y="' + ( height - 6 ) + '" text-anchor="middle">' + day( days[ i ] ) + '</text>';
		}

		// Hit targets, a full column per day.
		for ( i = 0; i < days.length; i++ ) {
			out += '<rect class="st-si-hit" data-i="' + i + '" x="' + ( m.left + i * band ) + '" y="' + m.top + '" width="' + band + '" height="' + ph + '"/>';
		}

		return out + '</svg>';
	}

	function performance( m ) {
		var event = state.event;
		var channels = 'share' === event ? m.shareChannels : m.clickChannels;
		var eventName = 'share' === event ? 'Share Events' : 'Referral Visits';
		var name = state.channel ? label( state.channel ) + ' ' + eventName.toLowerCase() : eventName;
		var tab = function( value, text ) {
			return '<button type="button" class="st-si-seg' + ( event === value ? ' is-active' : '' ) + '" data-event="' + value + '" aria-pressed="' + ( event === value ) + '">' + text + '</button>';
		};

		return '<section class="st-si-card st-si-performance">' +
			'<div class="st-si-card-head">' +
				'<div><p class="st-si-range">' + esc( m.rangeLabel ) + '</p><h2>Performance Over Time</h2>' +
				'<p class="st-si-note">Daily share events and the visits your shared links bring back.</p></div>' +
				'<div class="st-si-segs">' + tab( 'share', 'Sharing Activity' ) + tab( 'click', 'Referral Traffic' ) + '</div>' +
			'</div>' +
			'<div class="st-si-perf-body">' +
				'<div class="st-si-chart">' +
					'<p class="st-si-legend"><span class="st-si-key is-bar" style="background:' + esc( state.channel ? color( state.channel ) : BAR_COLOR ) + '"></span>' + esc( name ) +
					' <span class="st-si-key is-dashed"></span>Trending avg</p>' +
					'<div class="st-si-plot"></div>' +
					'<div class="st-si-tooltip" role="status" hidden></div>' +
					'<details class="st-si-table"><summary>View as table</summary><div class="st-si-table-body"></div></details>' +
				'</div>' +
				'<aside class="st-si-channels">' +
					'<p class="st-si-mini">Last 30 days</p>' +
					'<p class="st-si-big">' + num( 'share' === event ? m.shares : m.clicks ) + '</p>' +
					'<p class="st-si-note">' + eventName + '</p>' +
					( channels.length ? '<ul>' + channels.slice( 0, 8 ).map( function( c ) {
						return '<li><button type="button" data-channel="' + esc( c.channel ) + '" aria-pressed="' + ( state.channel === c.channel ) + '"' +
							( state.channel === c.channel ? ' class="is-active"' : '' ) + '>' +
							'<span class="st-si-dot" style="background:' + esc( color( c.channel ) ) + '"></span>' +
							'<span class="st-si-ch-name">' + esc( label( c.channel ) ) + '</span>' +
							'<span class="st-si-ch-value">' + num( c.value ) + '</span>' +
							'<span class="st-si-ch-pct">' + Math.round( c.percent ) + '%</span></button></li>';
					} ).join( '' ) + '</ul><p class="st-si-hint">Select a network to filter the chart. Select it again to clear.</p>' : '<p class="st-si-note">No activity yet.</p>' ) +
				'</aside>' +
			'</div>' +
			'</section>';
	}

	function quality( m ) {
		var leader = m.clickChannels[ 0 ];
		var perShare = m.shares ? ( m.clicks / m.shares ).toFixed( 2 ) : '—';
		var row = function( name, value, caption ) {
			return '<div class="st-si-row"><p>' + esc( name ) + '</p><p class="st-si-row-value">' + value + '</p>' + ( caption ? '<p class="st-si-mini">' + esc( caption ) + '</p>' : '' ) + '</div>';
		};

		return '<section class="st-si-card">' +
			'<p class="st-si-range">' + esc( m.rangeLabel ) + '</p><h2>Traffic Quality</h2>' +
			'<p class="st-si-note">How much return traffic your shared links are earning.</p>' +
			'<div class="st-si-quality">' +
			row( 'Referral Visits', num( m.clicks ), 'visits arriving from shared links' ) +
			row( 'Share Events', num( m.shares ), 'shares recorded in this range' ) +
			row( 'Visits Per Share', perShare, leader ? 'Most referral traffic comes from ' + label( leader.channel ) : '' ) +
			'</div></section>';
	}

	/* ---------- render ---------- */

	function metrics() {
		var days = dates( data.range );

		return {
			days: days,
			rangeLabel: longDay( data.range.start ) + ' – ' + longDay( data.range.end ),
			shares: total( data.current, 'share' ),
			clicks: total( data.current, 'click' ),
			prevShares: total( data.previous, 'share' ),
			prevClicks: total( data.previous, 'click' ),
			shareChannels: breakdown( data.current, 'share' ),
			clickChannels: breakdown( data.current, 'click' ),
			shareSeries: series( data.current, 'share', null, days ),
			pages: data.pages || { count: 0, previousCount: 0, top: [] },
		};
	}

	function meta() {
		var updated = new Date( data.fetchedAt * 1000 ).toLocaleString( undefined, {
			month: 'short',
			day: 'numeric',
			year: 'numeric',
			hour: 'numeric',
			minute: '2-digit',
		} );

		return '<div class="st-si-meta">' +
			'<span><strong>' + esc( data.domain ) + '</strong></span>' +
			'<span>Last updated ' + esc( updated ) + '. Refreshes once a day, when you open this page.</span>' +
			'</div>' +
			( data.refreshing
				? '<div class="notice notice-info inline"><p>Your analytics are being refreshed right now. Reload this page in a minute to see the latest.</p></div>'
				: data.stale
					? '<div class="notice notice-warning inline"><p>We couldn’t refresh your analytics, so these are from the last update. We’ll try again the next time you open this page.</p></div>'
					: '' );
	}

	function render() {
		var m = metrics();

		if ( ! m.shares && ! m.clicks ) {
			root.innerHTML = meta() + empty(
				'No sharing activity in the last 30 days',
				'We haven’t recorded any shares from ' + data.domain + ' in this range. After a share, analytics can take up to 24 hours to appear.'
			);
			return;
		}

		root.innerHTML = meta() +
			scorecards( m ) +
			performance( m ) +
			quality( m );

		drawChart( m );
	}

	function drawChart( m ) {
		var event = state.event;
		var values = series( data.current, event, state.channel, m.days );
		var avg = movingAverage( values );
		var name = ( state.channel ? label( state.channel ) + ' ' : '' ) + ( 'share' === event ? 'Share events' : 'Referral visits' );
		var plot = root.querySelector( '.st-si-plot' );
		var tooltip = root.querySelector( '.st-si-tooltip' );

		plot.innerHTML = chartSvg( m.days, values, state.channel ? color( state.channel ) : BAR_COLOR, name );

		root.querySelector( '.st-si-table-body' ).innerHTML = '<table class="widefat striped"><thead><tr><th scope="col">Date</th><th scope="col">' + esc( name ) + '</th><th scope="col">Trending avg</th></tr></thead><tbody>' +
			m.days.map( function( d, i ) {
				return '<tr><td>' + longDay( d ) + '</td><td>' + num( values[ i ] ) + '</td><td>' + num( avg[ i ] ) + '</td></tr>';
			} ).join( '' ) + '</tbody></table>';

		plot.onmousemove = function( e ) {
			var hit = e.target.closest( '.st-si-hit' );
			var i, rect, box, chart, bar;

			plot.querySelectorAll( '.st-si-bar.is-hover' ).forEach( function( el ) {
				el.classList.remove( 'is-hover' );
			} );

			if ( ! hit ) {
				tooltip.hidden = true;
				return;
			}

			i = +hit.getAttribute( 'data-i' );
			bar = plot.querySelector( '.st-si-bar[data-i="' + i + '"]' );
			if ( bar ) {
				bar.classList.add( 'is-hover' );
			}

			tooltip.innerHTML = '<strong>' + longDay( m.days[ i ] ) + '</strong><br>' + esc( name ) + ': ' + num( values[ i ] ) + '<br>Trending avg: ' + num( avg[ i ] );
			tooltip.hidden = false;

			// Above the pointer, kept inside the chart.
			rect = hit.getBoundingClientRect();
			chart = plot.parentNode;
			box = chart.getBoundingClientRect();
			tooltip.style.left = Math.min( Math.max( rect.left - box.left + rect.width / 2 - tooltip.offsetWidth / 2, 0 ), box.width - tooltip.offsetWidth ) + 'px';
			tooltip.style.top = Math.max( e.clientY - box.top - tooltip.offsetHeight - 12, 0 ) + 'px';
		};
		plot.onmouseleave = function() {
			tooltip.hidden = true;
		};
	}

	function empty( title, text, link ) {
		return '<div class="st-si-empty"><h2>' + esc( title ) + '</h2><p>' + esc( text ) + '</p>' +
			( link ? '<p><a class="button" href="' + esc( link[ 1 ] ) + '">' + esc( link[ 0 ] ) + '</a></p>' : '' ) + '</div>';
	}

	function showError( code ) {
		var messages = {
			unverified: [
				'Waiting for your site to be verified',
				'ShareThis verifies your site when your share buttons load on it. Make sure they are turned on and visible on your live site, then check back.',
				[ 'Check share buttons', config.settings ],
			],
			unauthorized: [
				'We couldn’t sign in to your ShareThis account',
				'Your ShareThis credentials were not accepted. Reconnecting your account from the share buttons settings usually fixes this.',
				[ 'Open share buttons settings', config.settings ],
			],
			busy: [
				'Updating your analytics',
				'Your analytics are being refreshed right now. Reload this page in a minute.',
			],
			disconnected: [
				'Connect your ShareThis account',
				'Set up your share buttons to connect this site to ShareThis, then reload this page.',
				[ 'Set up share buttons', config.settings ],
			],
			demo: [
				'Not available in this preview',
				'Sharing Intelligence shows the analytics of your own ShareThis account. Install the plugin on your site to see it.',
			],
			forbidden: [
				'You can’t view these analytics',
				'Only administrators can view sharing analytics. Ask an administrator for access.',
			],
		};
		var message = messages[ code ] || [
			'We couldn’t load your analytics',
			'ShareThis didn’t respond. We’ll try again the next time you open this page, after an hour.',
		];

		root.innerHTML = empty( message[ 0 ], message[ 1 ], message[ 2 ] );
	}

	function load() {
		var body = new FormData();

		body.append( 'action', config.action );
		body.append( 'nonce', config.nonce );

		fetch( config.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function( response ) {
				return response.json();
			} )
			.then( function( response ) {
				if ( response && response.success ) {
					data = response.data;
					render();
				} else {
					showError( response && response.data && response.data.code );
				}
			} )
			.catch( function() {
				showError( 'request_failed' );
			} );
	}

	function bind() {
		var resizeTimer;

		root.addEventListener( 'click', function( e ) {
			var seg = e.target.closest( '[data-event]' );
			var ch = e.target.closest( '[data-channel]' );
			var key;

			if ( seg ) {
				state.event = seg.getAttribute( 'data-event' );
				state.channel = null;
				render();
			} else if ( ch ) {
				key = ch.getAttribute( 'data-channel' );
				state.channel = state.channel === key ? null : key;
				render();
				root.querySelector( '[data-channel="' + key + '"]' ).focus();
			}
		} );

		window.addEventListener( 'resize', function() {
			clearTimeout( resizeTimer );
			resizeTimer = setTimeout( function() {
				if ( data && root.querySelector( '.st-si-plot' ) ) {
					drawChart( metrics() );
				}
			}, 150 );
		} );
	}

	return {
		boot: function( settings ) {
			config = settings;
			root = document.getElementById( 'st-si-root' );

			if ( ! root ) {
				return;
			}

			bind();

			if ( config.payload ) {
				data = config.payload;
				render();
			} else {
				load();
			}
		},
	};
}() );
