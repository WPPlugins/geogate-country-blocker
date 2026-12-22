jQuery(document).ready(function($) {
	var currentRange = '7';
	var charts = {};

	function showAnalyticsError(message) {
		$('#geogate-dashboard-content').html('<div class="geogate-an-error"><h3>' + esc_html(geogateAnalytics.i18n.couldNotLoad) + '</h3><p>' + esc_html(message) + '</p><button type="button" class="button button-primary" id="geogate-analytics-retry">' + esc_html(geogateAnalytics.i18n.tryAgain) + '</button></div>');
		$('#geogate-analytics-retry').on('click', loadDashboard);
	}

	function loadDashboard() {
		$('#geogate-dashboard-content').html('<div class="geogate-loading"><span class="spinner is-active"></span>' + esc_html(geogateAnalytics.i18n.loading) + '</div>');

		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'geogate_get_dashboard_stats',
				nonce: geogateAnalytics.nonce,
				range: currentRange
			},
			success: function(response) {
				if (response.success) {
					renderDashboard(response.data);
				} else {
					showAnalyticsError((response.data && response.data.message) ? response.data.message : geogateAnalytics.i18n.somethingWrong);
				}
			},
			error: function() {
				showAnalyticsError(geogateAnalytics.i18n.failedToLoad);
			}
		});
	}

	function renderDashboard(data) {
		// Destroy existing charts.
		Object.keys(charts).forEach(function(key) {
			if (charts[key]) {
				charts[key].destroy();
			}
		});
		charts = {};

		var countryMap = geogateAnalytics.countryMap;
		function countryName(code) {
			if (!code || code === 'XX') return geogateAnalytics.i18n.unknown;
			return countryMap[code] || code;
		}
		function shareOf(part, whole) {
			if (!whole) return 0;
			return Math.round((part / whole) * 1000) / 10;
		}

		var totalBlocks = parseInt(data.total_blocks) || 0;
		var rangeLabel = $('.geogate-range-btn.active').text();
		var html = '';

		// Overview band: the main number, with the other totals beside it.
		html += '<div class="geogate-an-overview">';
		html += '<div class="geogate-an-overview-main">';
		html += '<div class="geogate-an-overview-value">' + formatNumber(totalBlocks) + '</div>';
		html += '<div class="geogate-an-overview-label">' + esc_html(geogateAnalytics.i18n.blockedAttempts) + '</div>';
		html += '<div class="geogate-an-overview-sub">' + esc_html(rangeLabel) + '</div>';
		html += '</div>';
		html += '<div class="geogate-an-overview-side">';
		html += '<div class="geogate-an-mini"><div class="geogate-an-mini-value">' + formatNumber(data.unique_ips) + '</div><div class="geogate-an-mini-label">' + esc_html(geogateAnalytics.i18n.uniqueIps) + '</div></div>';
		html += '<div class="geogate-an-mini"><div class="geogate-an-mini-value">' + formatNumber(data.unique_countries) + '</div><div class="geogate-an-mini-label">' + esc_html(geogateAnalytics.i18n.countries) + '</div></div>';
		html += '<div class="geogate-an-mini"><div class="geogate-an-mini-value">' + formatNumber(data.all_time_total) + '</div><div class="geogate-an-mini-label">' + esc_html(geogateAnalytics.i18n.allTimeBlocks) + '</div></div>';
		html += '<div class="geogate-an-mini"><div class="geogate-an-mini-value">' + formatNumber(data.all_time_unique) + '</div><div class="geogate-an-mini-label">' + esc_html(geogateAnalytics.i18n.allTimeUniqueIps) + '</div></div>';
		html += '</div></div>';

		if (totalBlocks === 0) {
			html += '<div class="geogate-an-empty">';
			html += '<h3>' + esc_html(geogateAnalytics.i18n.noBlocksPeriod) + '</h3>';
			html += '<p>' + esc_html(geogateAnalytics.i18n.noBlocksHelp) + '</p>';
			html += '</div>';
		}

		// Main chart: blocks over time.
		html += '<div class="geogate-an-panel">';
		html += '<div class="geogate-an-panel-head"><h3>' + esc_html(geogateAnalytics.i18n.blockedOverTime) + '</h3><span class="geogate-an-panel-note">' + esc_html(rangeLabel) + '</span></div>';
		if (data.time_series && data.time_series.length > 0) {
			html += '<div class="geogate-an-canvas geogate-an-canvas-large"><canvas id="geogate-time-chart"></canvas></div>';
		} else {
			html += '<p class="geogate-an-nodata">' + esc_html(geogateAnalytics.i18n.noDataPeriod) + '</p>';
		}
		html += '</div>';

		// Countries and reasons, each with its ranked list.
		html += '<div class="geogate-an-grid">';

		html += '<div class="geogate-an-panel">';
		html += '<div class="geogate-an-panel-head"><h3>' + esc_html(geogateAnalytics.i18n.topCountries) + '</h3></div>';
		if (data.top_countries && data.top_countries.length > 0) {
			html += '<div class="geogate-an-canvas"><canvas id="geogate-countries-chart"></canvas></div>';
			html += '<div class="geogate-an-rank">';
			data.top_countries.forEach(function(d) {
				var share = shareOf(parseInt(d.count), totalBlocks);
				html += '<div class="geogate-an-rank-row"><span class="geogate-code-badge">' + esc_html(d.country_code) + '</span><span class="geogate-an-rank-name">' + esc_html(countryName(d.country_code)) + '</span><span class="geogate-an-rank-bar"><span style="width: ' + share + '%"></span></span><span class="geogate-an-rank-count">' + formatNumber(d.count) + ' · ' + share + '%</span></div>';
			});
			html += '</div>';
		} else {
			html += '<p class="geogate-an-nodata">' + esc_html(geogateAnalytics.i18n.noDataPeriod) + '</p>';
		}
		html += '</div>';

		html += '<div class="geogate-an-panel">';
		html += '<div class="geogate-an-panel-head"><h3>' + esc_html(geogateAnalytics.i18n.blockReasons) + '</h3></div>';
		if (data.block_reasons && data.block_reasons.length > 0) {
			html += '<div class="geogate-an-canvas"><canvas id="geogate-reasons-chart"></canvas></div>';
			html += '<div class="geogate-an-rank">';
			data.block_reasons.forEach(function(d) {
				var share = shareOf(parseInt(d.count), totalBlocks);
				html += '<div class="geogate-an-rank-row"><span class="geogate-an-rank-name">' + esc_html(d.reason) + '</span><span class="geogate-an-rank-bar"><span style="width: ' + share + '%"></span></span><span class="geogate-an-rank-count">' + formatNumber(d.count) + ' · ' + share + '%</span></div>';
			});
			html += '</div>';
		} else {
			html += '<p class="geogate-an-nodata">' + esc_html(geogateAnalytics.i18n.noDataPeriod) + '</p>';
		}
		html += '</div>';
		html += '</div>';

		// Top blocked IPs (the endpoint returns up to 20).
		html += '<div class="geogate-an-panel">';
		html += '<div class="geogate-an-panel-head"><h3>' + esc_html(geogateAnalytics.i18n.topIps) + '</h3><span class="geogate-an-panel-note">' + esc_html(geogateAnalytics.i18n.mostBlocksFirst) + '</span></div>';
		if (data.top_ips && data.top_ips.length > 0) {
			html += '<div class="geogate-an-table-wrap"><table class="wp-list-table widefat fixed striped">';
			html += '<thead><tr><th>' + esc_html(geogateAnalytics.i18n.ipAddress) + '</th><th>' + esc_html(geogateAnalytics.i18n.country) + '</th><th>' + esc_html(geogateAnalytics.i18n.blocks) + '</th><th>' + esc_html(geogateAnalytics.i18n.lastSeen) + '</th></tr></thead>';
			html += '<tbody>';
			data.top_ips.forEach(function(row) {
				html += '<tr>';
				html += '<td><code>' + esc_html(row.ip) + '</code></td>';
				html += '<td><span class="geogate-code-badge">' + esc_html(row.country_code || '-') + '</span> ' + esc_html(countryName(row.country_code)) + '</td>';
				html += '<td>' + formatNumber(row.count) + '</td>';
				html += '<td>' + esc_html(row.last_seen) + '</td>';
				html += '</tr>';
			});
			html += '</tbody></table></div>';
		} else {
			html += '<p class="geogate-an-nodata">' + esc_html(geogateAnalytics.i18n.noBlockedIps) + '</p>';
		}
		html += '</div>';

		$('#geogate-dashboard-content').html(html);

		// Time series chart.
		if (data.time_series && data.time_series.length > 0) {
			var timeCtx = document.getElementById('geogate-time-chart').getContext('2d');
			charts.time = new Chart(timeCtx, {
				type: 'line',
				data: {
					labels: data.time_series.map(function(d) { return d.period; }),
					datasets: [{
						label: geogateAnalytics.i18n.blockedAttempts,
						data: data.time_series.map(function(d) { return parseInt(d.count); }),
						borderColor: '#9a7b2d',
						backgroundColor: 'rgba(154, 123, 45, 0.10)',
						borderWidth: 2,
						pointRadius: 0,
						pointHoverRadius: 4,
						fill: true,
						tension: 0.3
					}]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					plugins: {
						legend: { display: false }
					},
					scales: {
						y: { beginAtZero: true, ticks: { precision: 0 } }
					}
				}
			});
		}

		// Countries chart.
		if (data.top_countries && data.top_countries.length > 0) {
			var countryCtx = document.getElementById('geogate-countries-chart').getContext('2d');
			var countryColors = [
				'#131518', '#9a7b2d', '#4a6b8a', '#7d8c74', '#b3382e',
				 '#8a7d5c', '#5b6b5a', '#3f444a', '#c2b28f', '#a8a294'
			];

			charts.countries = new Chart(countryCtx, {
				type: 'doughnut',
				data: {
					labels: data.top_countries.map(function(d) {
						return countryName(d.country_code) + ' (' + formatNumber(d.count) + ')';
					}),
					datasets: [{
						data: data.top_countries.map(function(d) { return parseInt(d.count); }),
						backgroundColor: countryColors,
						borderColor: '#ffffff',
						borderWidth: 2
					}]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					cutout: '60%',
					plugins: {
						legend: {
							position: 'right',
							labels: { boxWidth: 12 }
						}
					}
				}
			});
		}

		// Reasons chart.
		if (data.block_reasons && data.block_reasons.length > 0) {
			var reasonsCtx = document.getElementById('geogate-reasons-chart').getContext('2d');
			var reasonColors = ['#b3382e', '#9a7b2d', '#4a6b8a', '#7d8c74', '#5b6b5a'];

			charts.reasons = new Chart(reasonsCtx, {
				type: 'pie',
				data: {
					labels: data.block_reasons.map(function(d) { return d.reason + ' (' + formatNumber(d.count) + ')'; }),
					datasets: [{
						data: data.block_reasons.map(function(d) { return parseInt(d.count); }),
						backgroundColor: reasonColors,
						borderColor: '#ffffff',
						borderWidth: 2
					}]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					plugins: {
						legend: {
							position: 'right',
							labels: { boxWidth: 12 }
						}
					}
				}
			});
		}
	}


	function formatNumber(num) {
		// Always the exact recorded number, never an abbreviation
		// like 1.2K or 3.4M.
		return Number(num || 0).toLocaleString();
	}

	function esc_html(str) {
		return $('<div/>').text(str).html();
	}

	// Range selector click handler.
	$('.geogate-range-btn').on('click', function() {
		$('.geogate-range-btn').removeClass('active');
		$(this).addClass('active');
		currentRange = $(this).data('range');
		loadDashboard();
	});

	// Initial load.
	loadDashboard();
});
