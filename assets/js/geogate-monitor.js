jQuery(document).ready(function($) {
	var updateInterval = 3000; // Update every 3 seconds
	var seenVisitorKeys = {};
	var seenBlockKeys = {};
	var feedPrimed = false;
	var activityFeedLimit = 50;

	var countryMap = geogateMonitor.countryMap;

	function getCountryName(code) {
		if (!code || code === 'XX') return geogateMonitor.i18n.unknown;
		return countryMap[code] || code;
	}

	function formatTimeAgo(timestamp) {
		var seconds = Math.floor((Date.now() / 1000) - timestamp);
		if (seconds < 0) seconds = 0;
		if (seconds < 60) return seconds + 's ago';
		if (seconds < 3600) return Math.floor(seconds / 60) + 'm ago';
		return Math.floor(seconds / 3600) + 'h ago';
	}

	function updateMonitor() {
		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'geogate_get_live_monitor_data',
				nonce: geogateMonitor.nonce
			},
			timeout: 5000,
			success: function(response) {
				if (response.success) {
					renderMonitor(response.data);
				}
			},
			error: function() {
				// Continue trying on error
			}
		});
	}

	function renderMonitor(data) {
		// Update statistics cards.
		$('#geogate-active-now').text(data.statistics.active_now || 0);
		$('#geogate-today-visitors').text(data.statistics.today_visitors || 0);
		$('#geogate-today-blocks').text(data.statistics.today_blocks || 0);

		// Requests per minute: the server's real count of requests in
		// the last 60 seconds.
		$('#geogate-requests-per-minute').text(data.requests_last_minute || 0);

		// Update count badges: Active Now is the number of recorded
		// active visitors; the block badge is the real total for the
		// last hour, even when only the latest 20 are listed.
		$('#geogate-visitor-count').text((data.visitors || []).length);
		$('#geogate-block-count').text(typeof data.blocks_total !== 'undefined' ? data.blocks_total : (data.blocks || []).length);

		// Render visitors table.
		var $visitorsTable = $('#geogate-visitors-table');
		if (data.visitors && data.visitors.length > 0) {
			var html = '';
			data.visitors.forEach(function(v) {
				var isNew = v.requests === 1;
				var newRow = isNew ? ' geogate-new-row' : '';
				html += '<tr class="' + (isNew ? 'geogate-new-row' : '') + '">';
				html += '<td><code>' + escHtml(v.ip) + '</code>' + (v.blocked ? ' <span class="geogate-blocked-badge">Blocked</span>' : '') + '</td>';
				html += '<td><span class="geogate-code-badge">' + escHtml(v.country_code) + '</span> ' + escHtml(getCountryName(v.country_code)) + '</td>';
				html += '<td>' + v.requests + '</td>';
				html += '<td>' + formatTimeAgo(v.timestamp) + '</td>';
				html += '<td><span class="geogate-page-path" title="' + escHtml(v.request_uri) + '">' + escHtml(v.request_uri || '') + '</span></td>';
				html += '</tr>';
			});
			$visitorsTable.html(html);

			// Announce each new visitor in the feed exactly once. A
			// visitor is keyed by IP + first-seen time, so repeat polls
			// and request-count changes cannot announce them twice, and
			// the first poll only primes the list (no flood of old news).
			data.visitors.forEach(function(v) {
				var visitorKey = v.ip + '|' + (v.first_timestamp || v.first_seen || '');
				if (!seenVisitorKeys[visitorKey]) {
					seenVisitorKeys[visitorKey] = true;
					if (feedPrimed) {
						addFeedItem('visitor', v);
					}
				}
			});
		} else {
			$visitorsTable.html('<tr><td colspan="5" class="geogate-empty-state">' + escHtml(geogateMonitor.i18n.noActiveVisitors) + '</td></tr>');
		}

		// Render blocks table.
		var $blocksTable = $('#geogate-blocks-table');
		if (data.blocks && data.blocks.length > 0) {
			var html = '';
			data.blocks.forEach(function(b) {
				html += '<tr class="geogate-block-row">';
				html += '<td><code>' + escHtml(b.ip) + '</code></td>';
				html += '<td><span class="geogate-code-badge">' + escHtml(b.country_code) + '</span> ' + escHtml(getCountryName(b.country_code)) + '</td>';
				html += '<td>' + escHtml(b.reason) + '</td>';
				html += '<td>' + formatTimeAgo(b.timestamp) + '</td>';
				html += '</tr>';
			});
			if (typeof data.blocks_total !== 'undefined' && data.blocks_total > data.blocks.length) {
				html += '<tr><td colspan="4" class="geogate-table-note">' + escHtml(geogateMonitor.i18n.showingLatest) + ' ' + data.blocks.length + ' ' + escHtml(geogateMonitor.i18n.of) + ' ' + data.blocks_total + ' ' + escHtml(geogateMonitor.i18n.blocksLastHour) + '</td></tr>';
			}
			$blocksTable.html(html);

			// Announce each new block in the feed exactly once, oldest
			// first (the list arrives newest first).
			data.blocks.slice().reverse().forEach(function(b) {
				var blockKey = b.id ? 'log-' + b.id : b.ip + '|' + b.timestamp;
				if (!seenBlockKeys[blockKey]) {
					seenBlockKeys[blockKey] = true;
					if (feedPrimed) {
						addFeedItem('block', b);
					}
				}
			});
		} else {
			$blocksTable.html('<tr><td colspan="4" class="geogate-empty-state">' + escHtml(geogateMonitor.i18n.noRecentBlocks) + '</td></tr>');
		}

		// Render top countries.
		if (data.top_countries && data.top_countries.length > 0) {
			var html = '<div class="geogate-countries-grid">';
			var maxCount = data.top_countries[0].count;
			data.top_countries.forEach(function(c) {
				var percent = Math.round((c.count / maxCount) * 100);
				html += '<div class="geogate-country-item">';
				html += '<div class="geogate-country-flag"><span class="geogate-code-badge">' + escHtml(c.country_code) + '</span></div>';
				html += '<div class="geogate-country-info">';
				html += '<div class="geogate-country-name">' + escHtml(getCountryName(c.country_code)) + '</div>';
				html += '<div class="geogate-country-bar"><div class="geogate-country-bar-fill" style="width: ' + percent + '%"></div></div>';
				html += '<div class="geogate-country-count">' + Number(c.count).toLocaleString() + '</div>';
				html += '</div></div>';
			});
			html += '</div>';
			$('#geogate-countries-chart').html(html);
		} else {
			$('#geogate-countries-chart').html('<div class="geogate-empty-state">' + escHtml(geogateMonitor.i18n.noData) + '</div>');
		}
		feedPrimed = true;
	}

	function addFeedItem(type, data) {
		var $feed = $('#geogate-activity-feed');
		$feed.find('.geogate-feed-placeholder').remove();

		var item = $('<div class="geogate-feed-item geogate-feed-' + type + '">');
		// Show the time the event was recorded, not the time this
		// browser happened to notice it.
		var eventTs = type === 'visitor' ? (data.first_timestamp || data.timestamp) : data.timestamp;
		var time = eventTs ? new Date(eventTs * 1000).toLocaleTimeString() : new Date().toLocaleTimeString();

		if (type === 'visitor') {
			item.html('<span class="geogate-feed-time">[' + time + ']</span> ' +
				'<span class="geogate-feed-dot"></span> ' +
				'New visitor from <strong>' + escHtml(getCountryName(data.country_code)) + '</strong> ' +
				'<span class="geogate-feed-ip">(' + escHtml(data.ip) + ')</span>');
		} else if (type === 'block') {
			item.html('<span class="geogate-feed-time">[' + time + ']</span> ' +
				'<span class="geogate-feed-dot"></span> ' +
				'Blocked <strong>' + escHtml(getCountryName(data.country_code)) + '</strong> ' +
				'<span class="geogate-feed-ip">(' + escHtml(data.ip) + ')</span> - ' +
				'<span class="geogate-feed-reason">' + escHtml(data.reason) + '</span>');
		}

		$feed.prepend(item);

		// Limit feed items.
		var items = $feed.find('.geogate-feed-item');
		if (items.length > activityFeedLimit) {
			items.slice(activityFeedLimit).remove();
		}
	}

	function escHtml(str) {
		if (!str) return '';
		return $('<div/>').text(str).html();
	}

	// Clear feed button.
	$('#geogate-clear-feed').on('click', function() {
		$('#geogate-activity-feed').html('<div class="geogate-feed-placeholder">' + escHtml(geogateMonitor.i18n.waitingForActivity) + '</div>');
	});

	// Start monitoring.
	updateMonitor();
	setInterval(updateMonitor, updateInterval);

	// Update time-ago displays every 10 seconds.
	setInterval(function() {
		$('.geogate-new-row').removeClass('geogate-new-row');
	}, 10000);
});
