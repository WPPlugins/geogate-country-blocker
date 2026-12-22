<?php
/**
 * Plugin Name: GeoGate - Country Blocker
 * Description: Blocks all traffic to the website unless it meets the country filtering rules or accesses via a secret URL parameter. On activation, the admin’s country is auto‐added to the country list. Supports logging, blacklisting of IP addresses, custom block page, admin bypass, and optional email alerts. You can choose whether the country list acts as an allow‑list or a block‑list.
 * Version: 1.0.0
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * Author: DevOptix Technologies
 * Author URI: https://devoptixtech.com/
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: geogate-country-blocker
 */

if ( ! defined( 'ABSPATH' ) ) {
		exit; // Exit if accessed directly
}

require_once plugin_dir_path( __FILE__ ) . 'includes/class-geogate-geoip-locator.php';

/**
 * GeoGate 3.0.0 upgrade path.
 *
 * This plugin was previously released under a different name, with
 * different identifiers (the old ones are prefixed advcb_). The rename
 * to GeoGate changed every identifier, so existing sites keep nothing
 * unless their data is carried over. This migration copies the old options (including transients),
 * renames or merges the old log table, copies any GeoIP database files to
 * the new storage folder, and clears the old cron hook. It only ever runs
 * once, and it never overwrites a GeoGate value that already exists.
 * The legacy names below appear here on purpose: this is the one place
 * that still knows the old plugin.
 */
function geogate_migrate_from_advcb() {
	global $wpdb;

	$had_legacy = false;

	// Options and transients (transients live in the options table too).
	$legacy_options = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'advcb\_%' OR option_name LIKE '\_transient\_advcb\_%' OR option_name LIKE '\_transient\_timeout\_advcb\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. One-time rename migration between the plugin's own fixed table names.
	if ( $legacy_options ) {
		foreach ( $legacy_options as $row ) {
			$old_name = $row->option_name;
			if ( 0 === strpos( $old_name, '_transient_timeout_advcb_' ) ) {
				$new_name = '_transient_timeout_geogate_' . substr( $old_name, strlen( '_transient_timeout_advcb_' ) );
			} elseif ( 0 === strpos( $old_name, '_transient_advcb_' ) ) {
				$new_name = '_transient_geogate_' . substr( $old_name, strlen( '_transient_advcb_' ) );
			} else {
				$new_name = 'geogate_' . substr( $old_name, strlen( 'advcb_' ) );
			}

			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", $new_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
			if ( ! $exists ) {
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes to the plugin's own custom table; there is no core API for it.
					$wpdb->options,
					array(
						'option_name'  => $new_name,
						'option_value' => $row->option_value,
						'autoload'     => 'no',
					)
				); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename migration between the plugin's own fixed table names.
			}
			$had_legacy = true;
		}
	}

	// Log table: rename it, or merge its rows if the new table already exists.
	$old_table = $wpdb->prefix . 'advcb_block_logs';
	$new_table = $wpdb->prefix . 'geogate_block_logs';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. One-time rename migration between the plugin's own fixed table names.
		$had_legacy = true;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. One-time rename migration between the plugin's own fixed table names.
			$wpdb->query( "INSERT INTO `$new_table` ( ip, country_code, blocked_time, reason ) SELECT ip, country_code, blocked_time, reason FROM `$old_table`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are built from $wpdb->prefix only.
			$wpdb->query( "DROP TABLE IF EXISTS `$old_table`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is built from $wpdb->prefix only.
		} else {
			$wpdb->query( "RENAME TABLE `$old_table` TO `$new_table`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are built from $wpdb->prefix only.
		}
	}

	// GeoIP database files: carry the old database into the new storage
	// folder, so a migrated relative database path still resolves and
	// country lookups keep working after the upgrade. Only files that
	// pass the real MaxMind database check are copied, under their same
	// name (the migrated path points at that name), and the folder is
	// protected first: index.html plus the .htaccess deny rule are
	// written before any database lands in it, so a copied database is
	// never reachable over HTTP.
	$uploads = wp_upload_dir();
	if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
		$new_dir = trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . 'geogate-country-blocker';
		foreach ( array( 'advanced-country-blocker', 'geogate' ) as $old_slug ) {
			$old_dir = trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . $old_slug;
			if ( ! is_dir( $old_dir ) ) {
				continue;
			}
			$had_legacy = true;
			if ( ! is_dir( $new_dir ) ) {
				wp_mkdir_p( $new_dir );
			}
			if ( function_exists( 'geogate_protect_geoip_storage_dir' ) ) {
				geogate_protect_geoip_storage_dir( $new_dir );
			}
			$files = glob( trailingslashit( $old_dir ) . '*.mmdb' );
			if ( $files ) {
				foreach ( $files as $file ) {
					$dest = trailingslashit( $new_dir ) . basename( $file );
					if ( ! file_exists( $dest ) && true === geogate_validate_mmdb_file( $file ) ) {
						// The file was validated as a real MaxMind
						// database above; the destination is the
						// plugin's own protected uploads folder.
						copy( $file, $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copying the plugin's own validated database file into its own protected uploads folder, under the same name the migrated relative path points at.
					}
				}
			}
		}
		// If the stored database path is an absolute path into an old
		// folder and that file was just copied, point the option at the
		// new copy by its bare name, so the site no longer depends on
		// the old folder. A relative path needs no change: the locator
		// already resolves it inside the new folder.
		$db_path = get_option( 'geogate_geoip_db_path', '' );
		if ( is_string( $db_path ) && '' !== trim( $db_path ) ) {
			$normalized = wp_normalize_path( trim( $db_path ) );
			$old_base   = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
			if ( 0 === strpos( $normalized, $old_base ) ) {
				$basename = basename( $normalized );
				if ( file_exists( trailingslashit( $new_dir ) . $basename ) ) {
					update_option( 'geogate_geoip_db_path', $basename );
				}
			}
		}
	}

	wp_clear_scheduled_hook( 'advcb_cleanup_logs_event' );

	update_option( 'geogate_upgrade_300', 1 );

	return $had_legacy;
}

function geogate_maybe_migrate_from_advcb() {
	if ( get_option( 'geogate_upgrade_300' ) ) {
		return;
	}
	geogate_migrate_from_advcb();
}
add_action( 'plugins_loaded', 'geogate_maybe_migrate_from_advcb', 1 );

/**
 * Loads the GeoGate admin design and scripts on GeoGate screens only.
 * Pure presentation: no settings, hooks or logic are touched here.
 * Every admin script is a static file enqueued here; the only inline
 * values are the small data objects wp_localize_script() prints for
 * them (nonces, the country-name map and translated strings).
 */
function geogate_admin_enqueue_styles( $hook_suffix ) {
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check for styling.
	if ( ! in_array( $page, array( 'geogate_settings', 'geogate_block_logs', 'geogate_analytics', 'geogate_live_monitor' ), true ) ) {
		return;
	}
	wp_enqueue_style( 'geogate-admin', plugin_dir_url( __FILE__ ) . 'assets/css/admin.css', array(), '1.0.0' );

	if ( 'geogate_settings' === $page ) {
		wp_enqueue_script( 'geogate-settings', plugin_dir_url( __FILE__ ) . 'assets/js/geogate-settings.js', array( 'jquery' ), '1.0.0', true );
		wp_localize_script(
			'geogate-settings',
			'geogateSettings',
			array(
				'i18n' => array(
					'atLeastOneCountry'   => esc_html__( 'At least one country must be selected.', 'geogate-country-blocker' ),
					'blockedCountryCodes' => esc_html__( 'Blocked Country Codes', 'geogate-country-blocker' ),
					'allowedCountryCodes' => esc_html__( 'Allowed Country Codes', 'geogate-country-blocker' ),
					'blockedDesc'         => esc_html__( 'Select ISO country codes that should be blocked from accessing the site. Everyone else will be allowed automatically.', 'geogate-country-blocker' ),
					'allowedDesc'         => esc_html__( 'Select ISO country codes that are allowed to access the site. Visitors from all other countries will be blocked.', 'geogate-country-blocker' ),
					'regBlockedLabel'     => esc_html__( 'Countries that cannot register', 'geogate-country-blocker' ),
					'regAllowedLabel'     => esc_html__( 'Countries that can register', 'geogate-country-blocker' ),
					'regBlockedDesc'      => esc_html__( 'Visitors from these countries cannot create an account. Visitors from all other countries can register.', 'geogate-country-blocker' ),
					'regAllowedDesc'      => esc_html__( 'Only visitors from these countries can create an account. Visitors from all other countries cannot register.', 'geogate-country-blocker' ),
				),
			)
		);
	}

	if ( 'geogate_live_monitor' === $page ) {
		wp_enqueue_script( 'geogate-monitor', plugin_dir_url( __FILE__ ) . 'assets/js/geogate-monitor.js', array( 'jquery' ), '1.0.0', true );
		wp_localize_script(
			'geogate-monitor',
			'geogateMonitor',
			array(
				'nonce'      => wp_create_nonce( 'geogate_live_monitor_nonce' ),
				'countryMap' => array_slice( geogate_get_countries(), 1, null, true ),
				'i18n'       => array(
					'unknown'            => esc_html__( 'Unknown', 'geogate-country-blocker' ),
					'noActiveVisitors'   => esc_html__( 'No active visitors', 'geogate-country-blocker' ),
					'showingLatest'      => esc_html__( 'Showing the latest', 'geogate-country-blocker' ),
					'of'                 => esc_html__( 'of', 'geogate-country-blocker' ),
					'blocksLastHour'     => esc_html__( 'blocks from the last hour.', 'geogate-country-blocker' ),
					'noRecentBlocks'     => esc_html__( 'No recent blocks', 'geogate-country-blocker' ),
					'noData'             => esc_html__( 'No data available', 'geogate-country-blocker' ),
					'waitingForActivity' => esc_html__( 'Waiting for activity...', 'geogate-country-blocker' ),
				),
			)
		);
	}

	if ( 'geogate_analytics' === $page ) {
		wp_enqueue_script( 'geogate-chartjs', plugin_dir_url( __FILE__ ) . 'assets/js/chart.umd.js', array(), '4.6.1', true );
		wp_enqueue_script( 'geogate-analytics', plugin_dir_url( __FILE__ ) . 'assets/js/geogate-analytics.js', array( 'jquery', 'geogate-chartjs' ), '1.0.0', true );
		wp_localize_script(
			'geogate-analytics',
			'geogateAnalytics',
			array(
				'nonce'      => wp_create_nonce( 'geogate_analytics_nonce' ),
				'countryMap' => array_slice( geogate_get_countries(), 1, null, true ),
				'i18n'       => array(
					'couldNotLoad'     => esc_html__( 'Analytics could not be loaded', 'geogate-country-blocker' ),
					'tryAgain'         => esc_html__( 'Try Again', 'geogate-country-blocker' ),
					'loading'          => esc_html__( 'Loading analytics...', 'geogate-country-blocker' ),
					'somethingWrong'   => esc_html__( 'Something went wrong while loading analytics.', 'geogate-country-blocker' ),
					'failedToLoad'     => esc_html__( 'Failed to load analytics data.', 'geogate-country-blocker' ),
					'unknown'          => esc_html__( 'Unknown', 'geogate-country-blocker' ),
					'blockedAttempts'  => esc_html__( 'Blocked Attempts', 'geogate-country-blocker' ),
					'uniqueIps'        => esc_html__( 'Unique IPs', 'geogate-country-blocker' ),
					'countries'        => esc_html__( 'Countries', 'geogate-country-blocker' ),
					'allTimeBlocks'    => esc_html__( 'All Time Blocks', 'geogate-country-blocker' ),
					'allTimeUniqueIps' => esc_html__( 'All Time Unique IPs', 'geogate-country-blocker' ),
					'noBlocksPeriod'   => esc_html__( 'No blocks in this period', 'geogate-country-blocker' ),
					'noBlocksHelp'     => esc_html__( 'GeoGate has not blocked any visit in the selected time range. Try a longer range above, the all-time totals on the right cover everything recorded so far.', 'geogate-country-blocker' ),
					'blockedOverTime'  => esc_html__( 'Blocked Attempts Over Time', 'geogate-country-blocker' ),
					'noDataPeriod'     => esc_html__( 'No data for this period.', 'geogate-country-blocker' ),
					'topCountries'     => esc_html__( 'Top Blocked Countries', 'geogate-country-blocker' ),
					'blockReasons'     => esc_html__( 'Block Reasons', 'geogate-country-blocker' ),
					'topIps'           => esc_html__( 'Top Blocked IPs', 'geogate-country-blocker' ),
					'mostBlocksFirst'  => esc_html__( 'Most blocks first', 'geogate-country-blocker' ),
					'ipAddress'        => esc_html__( 'IP Address', 'geogate-country-blocker' ),
					'country'          => esc_html__( 'Country', 'geogate-country-blocker' ),
					'blocks'           => esc_html__( 'Blocks', 'geogate-country-blocker' ),
					'lastSeen'         => esc_html__( 'Last Seen', 'geogate-country-blocker' ),
					'noBlockedIps'     => esc_html__( 'No blocked IPs in this period.', 'geogate-country-blocker' ),
				),
			)
		);
	}
}
add_action( 'admin_enqueue_scripts', 'geogate_admin_enqueue_styles' );

/**
 * Shared branded header (brand bar + page tabs) shown on every GeoGate
 * admin screen. Presentation only.
 */
function geogate_render_admin_header( $active = '' ) {
	$pages = array(
		'settings'  => array( 'geogate_settings', __( 'Settings', 'geogate-country-blocker' ) ),
		'logs'      => array( 'geogate_block_logs', __( 'Block Logs', 'geogate-country-blocker' ) ),
		'analytics' => array( 'geogate_analytics', __( 'Analytics', 'geogate-country-blocker' ) ),
		'monitor'   => array( 'geogate_live_monitor', __( 'Live Monitor', 'geogate-country-blocker' ) ),
	);
	?>
	<div class="geogate-hero">
		<div class="geogate-hero-brand">
			<span class="geogate-logo" aria-hidden="true"><svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 2.8v5.4c0 4.4-2.9 8.3-7 9.8-4.1-1.5-7-5.4-7-9.8V5.8L12 3z"/><circle cx="12" cy="11" r="3.1"/><path d="M8.9 11h6.2M12 7.9c.9.9 1.3 1.9 1.3 3.1s-.4 2.2-1.3 3.1c-.9-.9-1.3-1.9-1.3-3.1S11.1 8.8 12 7.9z"/></svg></span>
			<span class="geogate-hero-text">
				<span class="geogate-hero-name">GeoGate - Country Blocker</span>
				<span class="geogate-hero-by"><?php esc_html_e( 'by DevOptix Technologies', 'geogate-country-blocker' ); ?></span>
				<span class="geogate-hero-tag"><?php esc_html_e( 'Allow or block visitors by country. Set it once, GeoGate checks every visit for you.', 'geogate-country-blocker' ); ?></span>
			</span>
		</div>
		<nav class="geogate-nav" aria-label="<?php esc_attr_e( 'GeoGate pages', 'geogate-country-blocker' ); ?>">
			<?php foreach ( $pages as $key => $page ) : ?>
				<a class="geogate-nav-link<?php echo $key === $active ? ' is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $page[0] ) ); ?>"><?php echo esc_html( $page[1] ); ?></a>
			<?php endforeach; ?>
		</nav>
	</div>
	<?php
}




/**
 * HELPER FUNCTION: Returns an array of ISO country codes mapped to country names.
 */
function geogate_get_countries() {
	return array(
		''   => 'Select a country',
		'AF' => 'Afghanistan',
		'AL' => 'Albania',
		'DZ' => 'Algeria',
		'AS' => 'American Samoa',
		'AD' => 'Andorra',
		'AO' => 'Angola',
		'AI' => 'Anguilla',
		'AQ' => 'Antarctica',
		'AG' => 'Antigua and Barbuda',
		'AR' => 'Argentina',
		'AM' => 'Armenia',
		'AW' => 'Aruba',
		'AU' => 'Australia',
		'AT' => 'Austria',
		'AZ' => 'Azerbaijan',
		'BS' => 'Bahamas',
		'BH' => 'Bahrain',
		'BD' => 'Bangladesh',
		'BB' => 'Barbados',
		'BY' => 'Belarus',
		'BE' => 'Belgium',
		'BZ' => 'Belize',
		'BJ' => 'Benin',
		'BM' => 'Bermuda',
		'BT' => 'Bhutan',
		'BO' => 'Bolivia',
		'BA' => 'Bosnia and Herzegovina',
		'BW' => 'Botswana',
		'BR' => 'Brazil',
		'BN' => 'Brunei',
		'BG' => 'Bulgaria',
		'BF' => 'Burkina Faso',
		'BI' => 'Burundi',
		'KH' => 'Cambodia',
		'CM' => 'Cameroon',
		'CA' => 'Canada',
		'CV' => 'Cape Verde',
		'KY' => 'Cayman Islands',
		'CF' => 'Central African Republic',
		'TD' => 'Chad',
		'CL' => 'Chile',
		'CN' => 'China',
		'CO' => 'Colombia',
		'KM' => 'Comoros',
		'CG' => 'Congo - Brazzaville',
		'CD' => 'Congo - Kinshasa',
		'CR' => 'Costa Rica',
		'CI' => 'Côte d’Ivoire',
		'HR' => 'Croatia',
		'CU' => 'Cuba',
		'CY' => 'Cyprus',
		'CZ' => 'Czech Republic',
		'DK' => 'Denmark',
		'DJ' => 'Djibouti',
		'DM' => 'Dominica',
		'DO' => 'Dominican Republic',
		'EC' => 'Ecuador',
		'EG' => 'Egypt',
		'SV' => 'El Salvador',
		'GQ' => 'Equatorial Guinea',
		'ER' => 'Eritrea',
		'EE' => 'Estonia',
		'ET' => 'Ethiopia',
		'FJ' => 'Fiji',
		'FI' => 'Finland',
		'FR' => 'France',
		'GF' => 'French Guiana',
		'PF' => 'French Polynesia',
		'GA' => 'Gabon',
		'GM' => 'Gambia',
		'GE' => 'Georgia',
		'DE' => 'Germany',
		'GH' => 'Ghana',
		'GI' => 'Gibraltar',
		'GR' => 'Greece',
		'GL' => 'Greenland',
		'GD' => 'Grenada',
		'GP' => 'Guadeloupe',
		'GU' => 'Guam',
		'GT' => 'Guatemala',
		'GG' => 'Guernsey',
		'GN' => 'Guinea',
		'GW' => 'Guinea-Bissau',
		'GY' => 'Guyana',
		'HT' => 'Haiti',
		'HN' => 'Honduras',
		'HK' => 'Hong Kong',
		'HU' => 'Hungary',
		'IS' => 'Iceland',
		'IN' => 'India',
		'ID' => 'Indonesia',
		'IR' => 'Iran',
		'IQ' => 'Iraq',
		'IE' => 'Ireland',
		'IM' => 'Isle of Man',
		'IL' => 'Israel',
		'IT' => 'Italy',
		'JM' => 'Jamaica',
		'JP' => 'Japan',
		'JE' => 'Jersey',
		'JO' => 'Jordan',
		'KZ' => 'Kazakhstan',
		'KE' => 'Kenya',
		'KI' => 'Kiribati',
		'KP' => 'North Korea',
		'KR' => 'South Korea',
		'KW' => 'Kuwait',
		'KG' => 'Kyrgyzstan',
		'LA' => 'Laos',
		'LV' => 'Latvia',
		'LB' => 'Lebanon',
		'LS' => 'Lesotho',
		'LR' => 'Liberia',
		'LY' => 'Libya',
		'LI' => 'Liechtenstein',
		'LT' => 'Lithuania',
		'LU' => 'Luxembourg',
		'MO' => 'Macao',
		'MK' => 'North Macedonia',
		'MG' => 'Madagascar',
		'MW' => 'Malawi',
		'MY' => 'Malaysia',
		'MV' => 'Maldives',
		'ML' => 'Mali',
		'MT' => 'Malta',
		'MH' => 'Marshall Islands',
		'MQ' => 'Martinique',
		'MR' => 'Mauritania',
		'MU' => 'Mauritius',
		'MX' => 'Mexico',
		'FM' => 'Micronesia',
		'MD' => 'Moldova',
		'MC' => 'Monaco',
		'MN' => 'Mongolia',
		'ME' => 'Montenegro',
		'MA' => 'Morocco',
		'MZ' => 'Mozambique',
		'MM' => 'Myanmar (Burma)',
		'NA' => 'Namibia',
		'NR' => 'Nauru',
		'NP' => 'Nepal',
		'NL' => 'Netherlands',
		'NC' => 'New Caledonia',
		'NZ' => 'New Zealand',
		'NI' => 'Nicaragua',
		'NE' => 'Niger',
		'NG' => 'Nigeria',
		'NO' => 'Norway',
		'OM' => 'Oman',
		'PK' => 'Pakistan',
		'PW' => 'Palau',
		'PS' => 'Palestinian Territories',
		'PA' => 'Panama',
		'PG' => 'Papua New Guinea',
		'PY' => 'Paraguay',
		'PE' => 'Peru',
		'PH' => 'Philippines',
		'PL' => 'Poland',
		'PT' => 'Portugal',
		'QA' => 'Qatar',
		'RO' => 'Romania',
		'RU' => 'Russia',
		'RW' => 'Rwanda',
		'SM' => 'San Marino',
		'SA' => 'Saudi Arabia',
		'SN' => 'Senegal',
		'RS' => 'Serbia',
		'SC' => 'Seychelles',
		'SL' => 'Sierra Leone',
		'SG' => 'Singapore',
		'SK' => 'Slovakia',
		'SI' => 'Slovenia',
		'SB' => 'Solomon Islands',
		'SO' => 'Somalia',
		'ZA' => 'South Africa',
		'ES' => 'Spain',
		'LK' => 'Sri Lanka',
		'SD' => 'Sudan',
		'SR' => 'Suriname',
		'SE' => 'Sweden',
		'CH' => 'Switzerland',
		'SY' => 'Syria',
		'TW' => 'Taiwan',
		'TJ' => 'Tajikistan',
		'TZ' => 'Tanzania',
		'TH' => 'Thailand',
		'TL' => 'Timor-Leste',
		'TG' => 'Togo',
		'TO' => 'Tonga',
		'TT' => 'Trinidad and Tobago',
		'TN' => 'Tunisia',
		'TR' => 'Turkey',
		'TM' => 'Turkmenistan',
		'UG' => 'Uganda',
		'UA' => 'Ukraine',
		'AE' => 'United Arab Emirates',
		'GB' => 'United Kingdom',
		'US' => 'United States',
		'UY' => 'Uruguay',
		'UZ' => 'Uzbekistan',
		'VU' => 'Vanuatu',
		'VE' => 'Venezuela',
		'VN' => 'Vietnam',
		'YE' => 'Yemen',
		'ZM' => 'Zambia',
		'ZW' => 'Zimbabwe',
	);
}

/**
 * Plugin Activation:
 * 1) Detect the activating admin’s IP and set that country in the country list.
 * 2) Create a custom DB table to log blocked attempts.
 * 3) Set default options including the filtering mode and logging.
 */
register_activation_hook( __FILE__, 'geogate_plugin_activation' );
function geogate_plugin_activation() {
	// Set the activating admin's country (fallback is RS)
	$admin_ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$country_code = 'RS';

	if ( ! empty( $admin_ip ) ) {
			// Activation only ever uses the local database: it never
			// contacts an external service without the owner's consent.
			$detected_country = geogate_geoip_lookup_via_database( $admin_ip );
		if ( is_string( $detected_country ) && ! empty( $detected_country ) ) {
				$country_code = $detected_country;
		}
	}
	// In allow mode, the admin’s country is the only allowed country.
	geogate_migrate_from_advcb();
	// In allow mode, the admin's country is the only allowed country. On an upgrade
	// from the plugin's previous release the migrated list is already there, so keep it.
	if ( false === get_option( 'geogate_allowed_countries', false ) ) {
		update_option( 'geogate_allowed_countries', array( $country_code ) );
	}

	// Create DB table for logs.
	global $wpdb;
	$table_name      = $wpdb->prefix . 'geogate_block_logs';
	$charset_collate = $wpdb->get_charset_collate();

	// dbDelta() parses the table name from the words right after
	// CREATE TABLE, so "IF NOT EXISTS" would make it read the table
	// as "IF" and never reconcile the log table's schema. dbDelta
	// creates the table only when it is missing anyway, so the plain
	// form is both correct and safe to run on every activation.
	$sql = "CREATE TABLE $table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        ip varchar(100) NOT NULL,
        country_code varchar(5) DEFAULT '' NOT NULL,
        blocked_time datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
        reason varchar(255) DEFAULT '' NOT NULL,
        PRIMARY KEY (id)
    ) $charset_collate;";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );

	geogate_ensure_activity_tables();

	// Set default options.
		add_option( 'geogate_secret_key', wp_generate_password( 24, false, false ) );
		add_option( 'geogate_blacklisted_ips', array() );
		add_option( 'geogate_trusted_ips', array() );
		add_option( 'geogate_send_email_alerts', false );
		add_option( 'geogate_alert_email', get_option( 'admin_email' ) );
		add_option( 'geogate_mode', 'allow' );
		add_option( 'geogate_block_page_title', 'Access Restricted' );
		add_option( 'geogate_block_message', 'We’re sorry, but your location is not allowed to view this site.' );
		add_option( 'geogate_enable_redirect', false );
		add_option( 'geogate_redirect_url', '' );
		add_option( 'geogate_redirect_status_code', 302 );
		add_option( 'geogate_http_status_code', 403 );
		add_option( 'geogate_log_retention_days', 30 );
		add_option( 'geogate_geoip_source', 'database' );
		add_option( 'geogate_geoip_db_path', '' );
		// CAPTCHA challenge options.
		add_option( 'geogate_enable_captcha', false );
		add_option( 'geogate_captcha_provider', 'recaptcha_v2' );
		add_option( 'geogate_captcha_site_key', '' );
		add_option( 'geogate_captcha_secret_key', '' );
		add_option( 'geogate_captcha_duration', 24 ); // Hours
		add_option( 'geogate_captcha_threshold', 0.5 ); // For reCAPTCHA v3

	if ( ! wp_next_scheduled( 'geogate_cleanup_logs_event' ) ) {
			wp_schedule_event( time(), 'daily', 'geogate_cleanup_logs_event' );
	}
}

register_deactivation_hook( __FILE__, 'geogate_plugin_deactivation' );
function geogate_plugin_deactivation() {
		wp_clear_scheduled_hook( 'geogate_cleanup_logs_event' );
}

add_action( 'init', 'geogate_ensure_cleanup_schedule' );
function geogate_ensure_cleanup_schedule() {
	if ( ! wp_next_scheduled( 'geogate_cleanup_logs_event' ) ) {
			wp_schedule_event( time(), 'daily', 'geogate_cleanup_logs_event' );
	}
}

/**
 * Admin notice: Warn if the bypass secret key is still the insecure default.
 * Addresses CVE-2026-1675.
 */
add_action( 'admin_notices', 'geogate_insecure_secret_key_notice' );
function geogate_insecure_secret_key_notice() {
	if ( ! current_user_can( 'manage_options' ) ) {
			return;
	}

		$secret_key = get_option( 'geogate_secret_key', '' );

	if ( empty( $secret_key ) || 'OpenSesame' === $secret_key ) {
			$settings_url = admin_url( 'admin.php?page=geogate_settings' );
			echo '<div class="notice notice-error"><p>';
			echo '<strong>' . esc_html__( 'GeoGate - Security Warning:', 'geogate-country-blocker' ) . '</strong> ';
		if ( 'OpenSesame' === $secret_key ) {
				printf(
						/* translators: %s: link to settings page */
					esc_html__( 'Your bypass secret key is set to the insecure default value. The URL bypass feature is disabled until you change it. Please %s to set a unique secret key.', 'geogate-country-blocker' ),
					'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'update your settings', 'geogate-country-blocker' ) . '</a>'
				);
		} else {
				printf(
						/* translators: %s: link to settings page */
					esc_html__( 'Your bypass secret key is empty. The URL bypass feature is disabled until you set one. Please %s to configure a secret key.', 'geogate-country-blocker' ),
					'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'update your settings', 'geogate-country-blocker' ) . '</a>'
				);
		}
			echo '</p></div>';
	}
}


/**
 * MAIN BLOCKING LOGIC
 */
function geogate_block_non_allowed_countries() {
	// Allow admins to bypass the blocking logic.
	if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
		return;
	}

	// Allow CAPTCHA verification AJAX requests to pass through.
	if ( wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'geogate_verify_captcha' === sanitize_key( wp_unslash( $_REQUEST['action'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The CAPTCHA verification request carries its own nonce, which is verified inside its handler; this check only lets that request reach the handler.
		return;
	}

	// wp-cron runs are the site talking to itself, not a visitor,
	// never block the site's own scheduled tasks.
	if ( defined( 'DOING_WP_CRON' ) && DOING_WP_CRON ) {
		return;
	}

	// Retrieve settings.
	$allowed_countries         = geogate_normalized_country_list( get_option( 'geogate_allowed_countries', array() ) );
	$secret_key                = get_option( 'geogate_secret_key', '' );
	$temporary_access_duration = HOUR_IN_SECONDS;

	// Refuse bypass if the secret key is empty or still the insecure default (CVE-2026-1675).
	$secret_key_is_secure = ! empty( $secret_key ) && 'OpenSesame' !== $secret_key;
		$blacklisted_ips  = get_option( 'geogate_blacklisted_ips', array() );
		$trusted_ips      = get_option( 'geogate_trusted_ips', array() );
	$send_email_alerts    = get_option( 'geogate_send_email_alerts', false );
	$alert_email          = get_option( 'geogate_alert_email', get_option( 'admin_email' ) );
	$mode                 = get_option( 'geogate_mode', 'allow' ); // 'allow' or 'block'

	// Get the visitor's IP address, the same helper (and the same
	// canonical written form) the tracker and the registration check
	// use, so an address is identical in the visitor list, the block
	// log and the block events.
	$ip = geogate_get_visitor_ip();

	if ( ! is_array( $blacklisted_ips ) ) {
			$blacklisted_ips = explode( ',', $blacklisted_ips );
	}
	if ( ! is_array( $trusted_ips ) ) {
			$trusted_ips = explode( ',', $trusted_ips );
	}

		$blacklisted_ips = array_map( 'trim', $blacklisted_ips );
		$trusted_ips     = array_map( 'trim', $trusted_ips );

		// 1) Check if IP is whitelisted explicitly.
	if ( in_array( $ip, $trusted_ips, true ) ) {
			return;
	}

		// 2) Check if IP is blacklisted.
	if ( in_array( $ip, $blacklisted_ips, true ) ) {
			$reason = __( 'Blacklisted IP', 'geogate-country-blocker' );
			geogate_record_block( $ip, 'XX', $reason, $send_email_alerts, $alert_email );
			geogate_show_block_page(
				array(
					'ip'           => $ip,
					'country_code' => 'XX',
					'reason'       => $reason,
				)
			);
			exit;
	}

		// 3) Check if IP is in the temporary whitelist.
		$whitelisted_ips = get_transient( 'geogate_whitelisted_ips' );
	if ( is_array( $whitelisted_ips ) && in_array( $ip, $whitelisted_ips, true ) ) {
			return; // temporary access granted
	}

		// 3.5) Check if IP has passed CAPTCHA challenge.
	if ( geogate_is_captcha_verified( $ip ) ) {
			return;
	}

	// 4) Determine the visitor's country code, through the shared
	// resolver, so the blocker judges the IP by the same country the
	// tracker records and the registration check uses.
	$country_code = geogate_resolve_country_code_for_ip( $ip );

	if ( ! $country_code ) {
		// If we cannot determine the visitor's country, allow access to avoid blocking legitimate users.
		return;
	}

		/*
		 * 5) Country Filtering Logic:
	 * In "allow" mode: if the visitor’s country is NOT in the list, then block.
	 * In "block" mode: if the visitor’s country IS in the list, then block.
	 * In both cases, if the secret key parameter is provided, grant temporary access.
	 */
	if ( $country_code ) {
		if ( 'allow' === $mode && ! in_array( $country_code, $allowed_countries, true ) ) {
			// Check if the secret key parameter exists and has a truthy value.
			if ( $secret_key_is_secure && isset( $_GET[ $secret_key ] ) && '1' === $_GET[ $secret_key ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the plugin's secret-key bypass parameter, a capability-style URL token the site owner shares deliberately; it is not form data and has no nonce by design.
				// Grant temporary access.
				if ( ! is_array( $whitelisted_ips ) ) {
					$whitelisted_ips = array();
				}
				$whitelisted_ips[] = $ip;
				$whitelisted_ips   = array_unique( $whitelisted_ips );
				set_transient( 'geogate_whitelisted_ips', $whitelisted_ips, $temporary_access_duration );

				// Optional: enqueue a redirect alert.
								add_action(
									'wp_enqueue_scripts',
									function () use ( $secret_key ) {
										wp_enqueue_script( 'geogate-alert', plugin_dir_url( __FILE__ ) . 'assets/js/geogate-alert.js', array(), '1.0.0', true );
										wp_localize_script(
											'geogate-alert',
											'geogate_redirect',
											array(
												'url'     => esc_url( remove_query_arg( $secret_key ) ),
												'message' => __( 'You have successfully gained temporary access for 60 minutes.', 'geogate-country-blocker' ),
											)
										);
									}
								);
				return;
			}

						$reason = __( 'Country not allowed', 'geogate-country-blocker' );
						geogate_record_block( $ip, $country_code, $reason, $send_email_alerts, $alert_email );

						// Check if CAPTCHA challenge is enabled - if so, show CAPTCHA instead of block page.
						$captcha_enabled = get_option( 'geogate_enable_captcha', false );
			if ( $captcha_enabled ) {
					geogate_show_captcha_challenge(
						array(
							'ip'           => $ip,
							'country_code' => $country_code,
							'reason'       => $reason,
						)
					);
					exit;
			}

						geogate_show_block_page(
							array(
								'ip'           => $ip,
								'country_code' => $country_code,
								'reason'       => $reason,
							)
						);
						exit;
		} elseif ( 'block' === $mode && in_array( $country_code, $allowed_countries, true ) ) {
			// Check if the secret key parameter exists and has a truthy value.
			if ( $secret_key_is_secure && isset( $_GET[ $secret_key ] ) && '1' === $_GET[ $secret_key ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same secret-key bypass read as in allow mode: a deliberate capability-style URL token, not form data.
				// Grant temporary access.
				if ( ! is_array( $whitelisted_ips ) ) {
					$whitelisted_ips = array();
				}
				$whitelisted_ips[] = $ip;
				$whitelisted_ips   = array_unique( $whitelisted_ips );
				set_transient( 'geogate_whitelisted_ips', $whitelisted_ips, $temporary_access_duration );

								add_action(
									'wp_enqueue_scripts',
									function () use ( $secret_key ) {
										wp_enqueue_script( 'geogate-alert', plugin_dir_url( __FILE__ ) . 'assets/js/geogate-alert.js', array(), '1.0.0', true );
										wp_localize_script(
											'geogate-alert',
											'geogate_redirect',
											array(
												'url'     => esc_url( remove_query_arg( $secret_key ) ),
												'message' => __( 'You have successfully gained temporary access for 60 minutes.', 'geogate-country-blocker' ),
											)
										);
									}
								);
				return;
			}

				$reason = __( 'Country blocked', 'geogate-country-blocker' );
				geogate_record_block( $ip, $country_code, $reason, $send_email_alerts, $alert_email );

				// Check if CAPTCHA challenge is enabled - if so, show CAPTCHA instead of block page.
				$captcha_enabled = get_option( 'geogate_enable_captcha', false );
			if ( $captcha_enabled ) {
						geogate_show_captcha_challenge(
							array(
								'ip'           => $ip,
								'country_code' => $country_code,
								'reason'       => $reason,
							)
						);
						exit;
			}

				geogate_show_block_page(
					array(
						'ip'           => $ip,
						'country_code' => $country_code,
						'reason'       => $reason,
					)
				);
				exit;
		}
	}
}
add_action( 'init', 'geogate_block_non_allowed_countries' );

/**
 * The one country resolver every part of the plugin uses, the
 * blocker, the activity tracker and the registration check all judge
 * an IP by the country this returns, never by separate lookups that
 * could disagree. Results are memoised for the request and cached for
 * a day; the cache key carries the GeoIP lookup method (and, for the
 * offline database, the file name and its modified time), so
 * switching the GeoIP source or replacing the database can never
 * leave one part of the plugin judging by the old source while
 * another part judges by the new one.
 */
function geogate_resolve_country_code_for_ip( $ip ) {
	static $memo = array();
	if ( isset( $memo[ $ip ] ) ) {
		return $memo[ $ip ];
	}

	$method  = function_exists( 'geogate_get_geoip_lookup_method' ) ? geogate_get_geoip_lookup_method() : 'database';
	$db_part = '';
	if ( 'database' === $method && function_exists( 'geogate_get_geoip_database_path' ) ) {
		$db_path = geogate_get_geoip_database_path();
		if ( is_string( $db_path ) && '' !== $db_path ) {
			$db_part = basename( $db_path ) . ':' . ( file_exists( $db_path ) ? (string) filemtime( $db_path ) : '' );
		}
	}

	$cache_key = 'geogate_country2_' . md5( $ip . '|' . $method . '|' . $db_part );
	$cached    = get_transient( $cache_key );
	if ( is_string( $cached ) && '' !== $cached ) {
		$memo[ $ip ] = $cached;
		return $cached;
	}

	$code = geogate_get_country_code_for_ip( $ip );
	if ( $code ) {
		set_transient( $cache_key, $code, DAY_IN_SECONDS );
		$memo[ $ip ] = $code;
	}
	return $code;
}

/**
 * Normalise a stored country list to upper-case two-letter codes with
 * no empties or duplicates. Comparisons are strict, so a list saved
 * as 'pk' would never match the looked-up 'PK', normalising when the
 * list is saved AND when it is read keeps the settings page, the
 * blocker and the registration check in agreement.
 */
function geogate_normalized_country_list( $value ) {
	if ( ! is_array( $value ) ) {
		$value = explode( ',', (string) $value );
	}
	$codes = array();
	foreach ( $value as $code ) {
		$code = strtoupper( trim( (string) $code ) );
		if ( 1 === preg_match( '/^[A-Z]{2}$/', $code ) ) {
			$codes[] = $code;
		}
	}
	return array_values( array_unique( $codes ) );
}

/**
 * The canonical written form of an IP address (IPv6 compressed and
 * lower-case), or '' when the value is not an IP address. The same
 * visitor must be the same string in the visitor list, the block log
 * and the block events, however the address arrived.
 */
function geogate_canonical_ip( $ip ) {
	$ip = trim( (string) $ip );
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return '';
	}
	$packed = inet_pton( $ip ); // The address was validated with filter_var() above.
	if ( false !== $packed ) {
		$canonical = inet_ntop( $packed );
		if ( is_string( $canonical ) && '' !== $canonical ) {
			return $canonical;
		}
	}
	return $ip;
}

/**
 * Write one row to the permanent block log (the record Block Logs and
 * Analytics read). Every block is written, there is no switch that
 * records a block on one page but not on another; how long rows are
 * kept is controlled by the Log Retention setting instead. Returns
 * the log row ID, or 0 when the write could not be made. A failed
 * write is retried once after making sure the table exists, instead
 * of losing the block silently.
 */
function geogate_write_block_log( $ip, $country_code, $reason ) {
	global $wpdb;
	$table_name = $wpdb->prefix . 'geogate_block_logs';
	$data       = array(
		'ip'           => $ip,
		'country_code' => $country_code ?: '',
		'blocked_time' => current_time( 'mysql' ),
		'reason'       => $reason,
	);
	$formats    = array( '%s', '%s', '%s', '%s' );

	$result = $wpdb->insert( $table_name, $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
	if ( false === $result ) {
		geogate_ensure_block_log_table();
		$result = $wpdb->insert( $table_name, $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
	}
	return false === $result ? 0 : (int) $wpdb->insert_id;
}

/**
 * Write one block event, the record the live monitor reads. Every
 * block is written here at the moment it happens, whether or not
 * permanent logging is enabled, and it is stamped with a Unix
 * timestamp, so Recent Blocks and Today Blocks on the monitor always
 * agree with the blocks that actually happened.
 */
function geogate_write_block_event( $ip, $country_code, $reason, $log_id = 0 ) {
	geogate_ensure_activity_tables();

	global $wpdb;
	$tables  = geogate_activity_tables();
	$data    = array(
		'ip'              => $ip,
		'country_code'    => $country_code ?: '',
		'reason'          => $reason,
		'event_time'      => current_time( 'mysql' ),
		'event_timestamp' => time(),
	);
	$formats = array( '%s', '%s', '%s', '%s', '%d' );
	if ( $log_id > 0 ) {
		$data['log_id'] = (int) $log_id;
		$formats[]      = '%d';
	}
	$wpdb->insert( $tables['events'], $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table for the plugin's own visitor and block records, there is no core API for it.

	// Throttled tidy-up: the monitor only ever shows the last day.
	if ( false === get_transient( 'geogate_block_events_cleanup' ) ) {
		set_transient( 'geogate_block_events_cleanup', time(), HOUR_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['events']} WHERE event_timestamp <= %d", time() - 2 * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
	}
}

/**
 * RECORD BLOCKED ATTEMPT IN DATABASE & (optionally) SEND EMAIL
 */
function geogate_record_block( $ip, $country_code, $reason, $send_email_alerts, $alert_email ) {
	// The permanent log first, then the block event the live monitor
	// reads, both written for every block, so no page can miss a
	// block the site just made.
	$log_id = geogate_write_block_log( $ip, $country_code, $reason );
	geogate_write_block_event( $ip, $country_code, $reason, $log_id );

	if ( $send_email_alerts && ! empty( $alert_email ) ) {
		$subject = 'GeoGate Alert: A visitor was blocked';
		$message = sprintf(
			"A visitor from IP: %s (country: %s) was blocked.\nReason: %s\nTime: %s",
			$ip,
			$country_code,
			$reason,
			current_time( 'mysql' )
		);
		wp_mail( $alert_email, $subject, $message );
	}
}

/**
 * SHOW A CUSTOM BLOCK PAGE (instead of default 403).
 */
function geogate_show_block_page( $context = array() ) {
		$redirect_enabled = (bool) get_option( 'geogate_enable_redirect', false );
		$redirect_url     = get_option( 'geogate_redirect_url', '' );

	if ( $redirect_enabled && ! empty( $redirect_url ) ) {
			$redirect_status           = (int) get_option( 'geogate_redirect_status_code', 302 );
			$allowed_redirect_statuses = array( 301, 302, 307, 308 );

		if ( ! in_array( $redirect_status, $allowed_redirect_statuses, true ) ) {
				$redirect_status = 302;
		}

			wp_safe_redirect( esc_url_raw( $redirect_url ), $redirect_status );
			exit;
	}

		$title       = get_option( 'geogate_block_page_title', 'Access Restricted' );
		$message     = get_option( 'geogate_block_message', 'We’re sorry, but your location is not allowed to view this site.' );
		$status_code = (int) get_option( 'geogate_http_status_code', 403 );

		$message     = geogate_replace_placeholders( $message, $context );
		$status_code = in_array( $status_code, apply_filters( 'geogate_allowed_http_status_codes', array( 403, 410, 451 ) ), true )
				? $status_code
				: 403;

		$content = '<h1>' . esc_html( $title ) . '</h1>' . wpautop( wp_kses_post( $message ) );

		wp_die(
			wp_kses_post( $content ),
			esc_html( $title ),
			array( 'response' => absint( $status_code ) )
		);
}

/**
 * REGISTER/INITIALIZE SETTINGS
 */
function geogate_register_settings() {
	// Register and sanitize the country codes list.
	register_setting(
		'geogate_options_group',
		'geogate_allowed_countries',
		array(
			'sanitize_callback' => 'geogate_sanitize_allowed_countries',
		)
	);

	// Register and sanitize secret key.
	register_setting(
		'geogate_options_group',
		'geogate_secret_key',
		array(
			'sanitize_callback' => 'geogate_sanitize_secret_key',
		)
	);

	// Register and sanitize blacklisted IPs.
		register_setting(
			'geogate_options_group',
			'geogate_blacklisted_ips',
			array(
				'sanitize_callback' => 'geogate_sanitize_blacklisted_ips',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_trusted_ips',
			array(
				'sanitize_callback' => 'geogate_sanitize_blacklisted_ips',
			)
		);

		// Register and sanitize email alert toggle.
		register_setting(
			'geogate_options_group',
			'geogate_send_email_alerts',
			array(
				'sanitize_callback' => 'geogate_sanitize_boolean',
			)
		);

	// Register and sanitize alert email.
	register_setting(
		'geogate_options_group',
		'geogate_alert_email',
		array(
			'sanitize_callback' => 'sanitize_email',
		)
	);

		// Register and sanitize the filtering mode.
		register_setting(
			'geogate_options_group',
			'geogate_mode',
			array(
				'sanitize_callback' => 'geogate_sanitize_mode',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_block_page_title',
			array(
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_block_message',
			array(
				'sanitize_callback' => 'geogate_sanitize_textarea',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_http_status_code',
			array(
				'sanitize_callback' => 'geogate_sanitize_http_status',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_enable_redirect',
			array(
				'sanitize_callback' => 'geogate_sanitize_boolean',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_redirect_url',
			array(
				'sanitize_callback' => 'geogate_sanitize_url',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_redirect_status_code',
			array(
				'sanitize_callback' => 'geogate_sanitize_redirect_status',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_log_retention_days',
			array(
				'sanitize_callback' => 'geogate_sanitize_positive_int',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_geoip_source',
			array(
				'sanitize_callback' => 'geogate_sanitize_geoip_source',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_geoip_db_path',
			array(
				'sanitize_callback' => 'geogate_sanitize_file_path',
			)
		);

		// Register CAPTCHA challenge settings.
		register_setting(
			'geogate_options_group',
			'geogate_enable_captcha',
			array(
				'sanitize_callback' => 'geogate_sanitize_boolean',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_captcha_provider',
			array(
				'sanitize_callback' => 'geogate_sanitize_captcha_provider',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_captcha_site_key',
			array(
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_captcha_secret_key',
			array(
				'sanitize_callback' => 'geogate_sanitize_captcha_secret_key',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_captcha_duration',
			array(
				'sanitize_callback' => 'geogate_sanitize_positive_int',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_captcha_threshold',
			array(
				'sanitize_callback' => 'geogate_sanitize_captcha_threshold',
			)
		);

		// Register registration-specific country blocking settings.
		register_setting(
			'geogate_options_group',
			'geogate_block_registration_by_country',
			array(
				'sanitize_callback' => 'geogate_sanitize_boolean',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_registration_mode',
			array(
				'sanitize_callback' => 'geogate_sanitize_mode',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_registration_countries',
			array(
				'sanitize_callback' => 'geogate_sanitize_allowed_countries',
			)
		);

		register_setting(
			'geogate_options_group',
			'geogate_registration_blocked_message',
			array(
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
}
add_action( 'admin_init', 'geogate_register_settings' );

/**
 * Clean up log entries based on retention setting.
 */
function geogate_cleanup_logs() {
		$retention_days = absint( get_option( 'geogate_log_retention_days', 30 ) );

	if ( $retention_days <= 0 ) {
			return;
	}

		global $wpdb;
		$table_name = $wpdb->prefix . 'geogate_block_logs';

		$gg_tz     = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$threshold = ( new DateTimeImmutable( 'now', $gg_tz ) )->modify( '-' . $retention_days . ' days' )->format( 'Y-m-d H:i:s' );

		$wpdb->query( $wpdb->prepare( "DELETE FROM $table_name WHERE blocked_time < %s", $threshold ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
}
add_action( 'geogate_cleanup_logs_event', 'geogate_cleanup_logs' );

/**
 * Block/allow user registration based on country.
 */
function geogate_restrict_registration_by_country( $errors, $sanitized_user_login, $user_email ) {
	// Check if feature is enabled
	if ( ! get_option( 'geogate_block_registration_by_country', false ) ) {
		return $errors;
	}

	// Get configured countries
	$countries = geogate_normalized_country_list( get_option( 'geogate_registration_countries', array() ) );
	if ( empty( $countries ) ) {
		return $errors;
	}

	// Get mode and user's country code (the shared resolver, so the
	// registration check judges the IP by the same country as the
	// blocker and the tracker).
	$mode         = get_option( 'geogate_registration_mode', 'block' );
	$country_code = geogate_resolve_country_code_for_ip( geogate_get_visitor_ip() );

	$should_block = false;

	if ( 'block' === $mode ) {
		// Block mode: block if country is in the list
		$should_block = in_array( $country_code, $countries, true );
	} else {
		// Allow mode: block if country is NOT in the list
		$should_block = ! in_array( $country_code, $countries, true );
	}

	if ( $should_block ) {
		$error_message = get_option(
			'geogate_registration_blocked_message',
			__( 'Registrations from your location are not allowed.', 'geogate-country-blocker' )
		);
		$error_message = apply_filters( 'geogate_registration_blocked_message', $error_message, $country_code );
		$errors->add( 'country_blocked', $error_message );
	}

	return $errors;
}
add_filter( 'registration_errors', 'geogate_restrict_registration_by_country', 10, 3 );

/**
 * Log blocked registration attempt.
 * Runs before user is created, captures the attempt at validation time.
 */
function geogate_log_blocked_registration_attempt( $errors, $sanitized_user_login, $user_email ) {
	// Only log if this is a country block error
	if ( ! in_array( 'country_blocked', $errors->get_error_codes(), true ) ) {
		return $errors;
	}

	// Recorded through the same writers as a page block, so a blocked
	// registration lands in the block log (when logging is enabled)
	// and in the block events the live monitor reads, never in one
	// place but not the other.
	$ip           = geogate_get_visitor_ip();
	$country_code = geogate_resolve_country_code_for_ip( $ip );
	$reason       = 'Registration attempt blocked: ' . $sanitized_user_login;
	$log_id       = geogate_write_block_log( $ip, $country_code, $reason );
	geogate_write_block_event( $ip, $country_code, $reason, $log_id );

	return $errors;
}
add_filter( 'registration_errors', 'geogate_log_blocked_registration_attempt', 11, 3 );

/**
 * The sidebar menu icon: the same shield-globe mark as the header
 * bar logo (identical path data), as a data URI in the sidebar's
 * grey, so the plugin shows one logo everywhere.
 */
function geogate_menu_icon() {
	$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a7aaad" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 2.8v5.4c0 4.4-2.9 8.3-7 9.8-4.1-1.5-7-5.4-7-9.8V5.8L12 3z"/><circle cx="12" cy="11" r="3.1"/><path d="M8.9 11h6.2M12 7.9c.9.9 1.3 1.9 1.3 3.1s-.4 2.2-1.3 3.1c-.9-.9-1.3-1.9-1.3-3.1S11.1 8.8 12 7.9z"/></svg>';
	return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes the plugin's own static SVG menu icon as a data URI, as WordPress expects for add_menu_page().
}

/**
 * ADD MENU PAGE
 */
function geogate_register_options_page() {
	add_menu_page(
		'GeoGate - Country Blocker',
		'GeoGate - Country Blocker',
		'manage_options',
		'geogate_settings',
		'geogate_options_page',
		geogate_menu_icon(),
		60
	);

	// Add a sub-page for logs.
	add_submenu_page(
		'geogate_settings',
		'Block Logs',
		'Block Logs',
		'manage_options',
		'geogate_block_logs',
		'geogate_block_logs_page'
	);

	// Add a sub-page for analytics dashboard.
	add_submenu_page(
		'geogate_settings',
		'Analytics Dashboard',
		'Analytics',
		'manage_options',
		'geogate_analytics',
		'geogate_analytics_dashboard_page'
	);

	// Add a sub-page for real-time activity monitor.
	add_submenu_page(
		'geogate_settings',
		'Real-Time Monitor',
		'Live Monitor',
		'manage_options',
		'geogate_live_monitor',
		'geogate_live_monitor_page'
	);
}
add_action( 'admin_menu', 'geogate_register_options_page' );

/**
 * MAIN SETTINGS PAGE with Dynamic Country Select Boxes
 */
/**
 * The value shown in a secret-key settings field: the mask characters when
 * a secret is stored, so the real secret is never printed into the page,
 * and empty when none is stored so the admin can type a new one.
 */
function geogate_masked_secret_field_value( $stored ) {
		return '' !== (string) $stored ? '••••••••••••••••' : '';
}

/**
 * Whether a submitted secret-key field still holds the mask characters,
 * meaning the admin left the field untouched and the stored secret must
 * be kept.
 */
function geogate_secret_field_is_mask( $value ) {
		return false !== strpos( (string) $value, '•' );
}

function geogate_options_page() {
	// Get current filtering mode to adjust labels.
	$mode          = get_option( 'geogate_mode', 'allow' );
	$list_label    = ( 'block' === $mode ) ? __( 'Blocked Country Codes', 'geogate-country-blocker' ) : __( 'Allowed Country Codes', 'geogate-country-blocker' );
		$list_desc = ( 'block' === $mode )
				? __( 'Select ISO country codes that should be blocked from accessing the site. Everyone else will be allowed automatically.', 'geogate-country-blocker' )
				: __( 'Select ISO country codes that are allowed to access the site. Visitors from all other countries will be blocked.', 'geogate-country-blocker' );

	// Retrieve the saved countries. Ensure we have an array.
	$selected_countries = get_option( 'geogate_allowed_countries', array() );
	if ( ! is_array( $selected_countries ) ) {
		$selected_countries = explode( ',', $selected_countries );
	}
	// Always display at least one select box.
	if ( empty( $selected_countries ) ) {
		$selected_countries = array( '' );
	}

	// Get the complete list of countries.
	$countries = geogate_get_countries();

	$trusted_ips = get_option( 'geogate_trusted_ips', array() );
	if ( is_array( $trusted_ips ) ) {
		$trusted_ips = implode( ',', array_filter( array_map( 'trim', $trusted_ips ) ) );
	}

	$geoip_source      = get_option( 'geogate_geoip_source', 'database' );
	$geoip_db_path     = geogate_get_geoip_database_path();
	$geoip_db_readable = $geoip_db_path && file_exists( $geoip_db_path ) && is_readable( $geoip_db_path );
	$geoip_storage_dir = geogate_get_geoip_storage_dir();

	$block_page_title   = get_option( 'geogate_block_page_title', 'Access Restricted' );
	$block_message      = get_option( 'geogate_block_message', 'We\'re sorry, but your location is not allowed to view this site.' );
	$http_status_code   = (int) get_option( 'geogate_http_status_code', 403 );
	$enable_redirect    = (bool) get_option( 'geogate_enable_redirect', false );
	$redirect_url       = get_option( 'geogate_redirect_url', '' );
	$redirect_status    = (int) get_option( 'geogate_redirect_status_code', 302 );
	$log_retention_days = absint( get_option( 'geogate_log_retention_days', 30 ) );

	// Get current secret key for display.
	$current_secret_key = get_option( 'geogate_secret_key', '' );

	// CAPTCHA settings.
	$captcha_enabled   = get_option( 'geogate_enable_captcha', false );
	$captcha_provider  = get_option( 'geogate_captcha_provider', 'recaptcha_v2' );
	$captcha_site_key  = get_option( 'geogate_captcha_site_key', '' );
	$captcha_duration  = get_option( 'geogate_captcha_duration', 24 );
	$captcha_threshold = get_option( 'geogate_captcha_threshold', 0.5 );

	// Registration blocking settings.
	$reg_block_enabled      = get_option( 'geogate_block_registration_by_country', false );
	$reg_mode               = get_option( 'geogate_registration_mode', 'block' );
	$reg_selected_countries = get_option( 'geogate_registration_countries', array() );
	$reg_blocked_message    = get_option( 'geogate_registration_blocked_message', __( 'Registrations from your location are not allowed.', 'geogate-country-blocker' ) );
	?>
	<div class="wrap geogate-settings-wrap">
		<?php geogate_render_admin_header( 'settings' ); ?>
		<h1><?php esc_html_e( 'GeoGate Settings', 'geogate-country-blocker' ); ?></h1>
		<?php settings_errors(); ?>

		<div class="geogate-howto">
			<span class="geogate-howto-step"><strong>1.</strong> <?php esc_html_e( 'Pick the countries below', 'geogate-country-blocker' ); ?></span>
			<span class="geogate-howto-arrow" aria-hidden="true">&rarr;</span>
			<span class="geogate-howto-step"><strong>2.</strong> <?php esc_html_e( 'Choose Allow or Block for that list', 'geogate-country-blocker' ); ?></span>
			<span class="geogate-howto-arrow" aria-hidden="true">&rarr;</span>
			<span class="geogate-howto-step"><strong>3.</strong> <?php esc_html_e( 'Press Save Changes, it applies right away', 'geogate-country-blocker' ); ?></span>
		</div>

		<form method="post" action="options.php" id="geogate-settings-form">
			<?php settings_fields( 'geogate_options_group' ); ?>
			<?php do_settings_sections( 'geogate_options_group' ); ?>

			<!-- Settings Grid -->
			<div class="geogate-settings-grid">

				<!-- Country Filtering Card -->
				<div class="geogate-settings-card">
					<div class="geogate-card-header">
						<h2><?php esc_html_e( 'Country Filtering', 'geogate-country-blocker' ); ?></h2>
					</div>
					<div class="geogate-card-content">
						<div class="geogate-field-group">
							<label class="geogate-field-label"><?php esc_html_e( 'How should the country list below work?', 'geogate-country-blocker' ); ?></label>
							<div class="geogate-mode-switch">
								<label class="geogate-mode-option">
									<input type="radio" name="geogate_mode" value="allow" <?php checked( 'allow', get_option( 'geogate_mode', 'allow' ) ); ?> />
									<span class="geogate-mode-body">
										<span class="geogate-mode-title"><?php esc_html_e( 'Allow only these countries', 'geogate-country-blocker' ); ?></span>
										<span class="geogate-mode-desc"><?php esc_html_e( 'Only visitors from the countries you pick below can open your site. Everyone else is blocked.', 'geogate-country-blocker' ); ?></span>
									</span>
								</label>
								<label class="geogate-mode-option">
									<input type="radio" name="geogate_mode" value="block" <?php checked( 'block', get_option( 'geogate_mode', 'allow' ) ); ?> />
									<span class="geogate-mode-body">
										<span class="geogate-mode-title"><?php esc_html_e( 'Block these countries', 'geogate-country-blocker' ); ?></span>
										<span class="geogate-mode-desc"><?php esc_html_e( 'Visitors from the countries you pick below are blocked. Everyone else can open your site.', 'geogate-country-blocker' ); ?></span>
									</span>
								</label>
							</div>
						</div>

						<div class="geogate-field-group">
							<label id="geogate_country_list_label"><?php echo esc_html( $list_label ); ?></label>
							<p class="geogate-field-description" id="geogate_country_list_desc"><?php echo esc_html( $list_desc ); ?></p>
							<div id="geogate_country_selector_container">
								<?php foreach ( $selected_countries as $country ) : ?>
									<div class="geogate_country_selector">
										<select name="geogate_allowed_countries[]">
											<?php foreach ( $countries as $code => $name ) : ?>
												<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $country, $code ); ?>>
													<?php echo esc_html( $name ); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<button type="button" class="button button-small geogate_remove_country">✕</button>
									</div>
								<?php endforeach; ?>
							</div>
							<button type="button" id="geogate_add_country" class="button button-secondary">
								+ <?php esc_html_e( 'Add Country', 'geogate-country-blocker' ); ?>
							</button>
						</div>
					</div>
				</div>

				<!-- Registration Blocking Card -->
				<div class="geogate-settings-card">
					<div class="geogate-card-header">
						<h2><?php esc_html_e( 'Registration Blocking', 'geogate-country-blocker' ); ?></h2>
					</div>
					<div class="geogate-card-content">
						<div class="geogate-field-group">
							<label>
								<input type="checkbox" name="geogate_block_registration_by_country" value="1" <?php checked( $reg_block_enabled, true ); ?> />
								<span><?php esc_html_e( 'Enable country-based registration blocking', 'geogate-country-blocker' ); ?></span>
							</label>
							<p class="geogate-field-description">
								<?php esc_html_e( 'When enabled, users from selected countries can view your site but registration is restricted.', 'geogate-country-blocker' ); ?>
							</p>
						</div>

						<div class="geogate-field-group">
							<label class="geogate-field-label"><?php esc_html_e( 'How should the registration country list work?', 'geogate-country-blocker' ); ?></label>
							<div class="geogate-mode-switch">
								<label class="geogate-mode-option">
									<input type="radio" name="geogate_registration_mode" value="allow" <?php checked( 'allow', $reg_mode ); ?> />
									<span class="geogate-mode-body">
										<span class="geogate-mode-title"><?php esc_html_e( 'Allow only these countries', 'geogate-country-blocker' ); ?></span>
										<span class="geogate-mode-desc"><?php esc_html_e( 'Only visitors from the countries you pick below can create an account.', 'geogate-country-blocker' ); ?></span>
									</span>
								</label>
								<label class="geogate-mode-option">
									<input type="radio" name="geogate_registration_mode" value="block" <?php checked( 'block', $reg_mode ); ?> />
									<span class="geogate-mode-body">
										<span class="geogate-mode-title"><?php esc_html_e( 'Block these countries', 'geogate-country-blocker' ); ?></span>
										<span class="geogate-mode-desc"><?php esc_html_e( 'Visitors from the countries you pick below cannot create an account. Everyone else can.', 'geogate-country-blocker' ); ?></span>
									</span>
								</label>
							</div>
						</div>

						<div class="geogate-field-group">
							<label id="geogate_reg_list_label"><?php echo esc_html( 'block' === $reg_mode ? __( 'Countries that cannot register', 'geogate-country-blocker' ) : __( 'Countries that can register', 'geogate-country-blocker' ) ); ?></label>
							<p class="geogate-field-description" id="geogate_reg_list_desc"><?php echo esc_html( 'block' === $reg_mode ? __( 'Visitors from these countries cannot create an account. Visitors from all other countries can register.', 'geogate-country-blocker' ) : __( 'Only visitors from these countries can create an account. Visitors from all other countries cannot register.', 'geogate-country-blocker' ) ); ?></p>
							<div id="geogate_registration_country_selector_container">
								<?php
								$reg_countries = is_array( $reg_selected_countries ) ? $reg_selected_countries : array();
								if ( empty( $reg_countries ) ) {
									$reg_countries = array( '' );
								}
								foreach ( $reg_countries as $country ) :
									?>
									<div class="geogate_country_selector">
										<select name="geogate_registration_countries[]">
											<?php foreach ( $countries as $code => $name ) : ?>
												<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $country, $code ); ?>>
													<?php echo esc_html( $name ); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<button type="button" class="button button-small geogate_remove_country">✕</button>
									</div>
								<?php endforeach; ?>
							</div>
							<button type="button" id="geogate_add_registration_country" class="button button-secondary">
								+ <?php esc_html_e( 'Add Country', 'geogate-country-blocker' ); ?>
							</button>
						</div>

						<div class="geogate-field-group">
							<label for="geogate_registration_blocked_message"><?php esc_html_e( 'Blocked Registration Message', 'geogate-country-blocker' ); ?></label>
							<input type="text"
									id="geogate_registration_blocked_message"
									name="geogate_registration_blocked_message"
									value="<?php echo esc_attr( $reg_blocked_message ); ?>"
									class="regular-text" />
							<p class="geogate-field-description">
								<?php esc_html_e( 'Message shown to users when their registration is blocked based on country.', 'geogate-country-blocker' ); ?>
							</p>
						</div>
					</div>
				</div>

				<!-- GeoIP Settings Card -->
				<div class="geogate-settings-card">
					<div class="geogate-card-header">
						<h2><?php esc_html_e( 'GeoIP Lookup', 'geogate-country-blocker' ); ?></h2>
					</div>
					<div class="geogate-card-content">
						<div class="geogate-field-group">
							<label><?php esc_html_e( 'Lookup Method', 'geogate-country-blocker' ); ?></label>
							<select name="geogate_geoip_source" class="geogate-select">
								<option value="database" <?php selected( $geoip_source, 'database' ); ?>><?php esc_html_e( 'Local MaxMind Database (offline, recommended)', 'geogate-country-blocker' ); ?></option>
								<option value="api" <?php selected( $geoip_source, 'api' ); ?>><?php esc_html_e( 'Remote API (ip-api.com)', 'geogate-country-blocker' ); ?></option>
							</select>
							<p class="geogate-field-description">
								<?php esc_html_e( 'Local Database is the default: lookups run on your own server and no visitor data leaves it. Choose Remote API only if you want the quick setup, in API mode each visitor IP address is sent to ip-api.com to find its country.', 'geogate-country-blocker' ); ?>
							</p>
							<?php if ( 'database' === $geoip_source && ! $geoip_db_readable ) : ?>
								<p class="geogate-field-warning">
									<span class="dashicons dashicons-warning"></span>
									<?php esc_html_e( 'Local lookup is selected but no database is readable yet, so visitor countries cannot be determined and visits are allowed until you upload a database or switch to the Remote API.', 'geogate-country-blocker' ); ?>
								</p>
							<?php endif; ?>
							<?php if ( 'api' === $geoip_source ) : ?>
								<p class="geogate-field-warning">
									<span class="dashicons dashicons-warning"></span>
									<?php esc_html_e( 'Remote API is selected: every visitor IP address is sent to ip-api.com to find its country.', 'geogate-country-blocker' ); ?>
								</p>
							<?php endif; ?>
						</div>

						<div class="geogate-field-group">
							<label><?php esc_html_e( 'Database Status', 'geogate-country-blocker' ); ?></label>
							<?php if ( $geoip_db_readable ) : ?>
								<div class="geogate-status geogate-status-success">
									<span class="dashicons dashicons-yes-alt"></span>
									<?php /* translators: %s: database filename */ ?>
									<span><?php printf( esc_html__( 'Using %s', 'geogate-country-blocker' ), '<code>' . esc_html( basename( $geoip_db_path ) ) . '</code>' ); ?></span>
								</div>
								<?php
								$db_details = array();
								if ( $geoip_db_path ) {
									if ( function_exists( 'size_format' ) ) {
										$size = is_readable( $geoip_db_path ) ? filesize( $geoip_db_path ) : false;
										if ( false !== $size ) {
											$db_details[] = size_format( $size );
										}
									}
									$modified = is_readable( $geoip_db_path ) ? filemtime( $geoip_db_path ) : false;
									if ( $modified ) {
										$db_details[] = esc_html__( 'updated', 'geogate-country-blocker' ) . ' ' . date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $modified );
									}
								}
								if ( ! empty( $db_details ) ) {
									echo '<p class="geogate-field-description">(' . esc_html( implode( ', ', $db_details ) ) . ')</p>';
								}
								?>
							<?php else : ?>
								<div class="geogate-status geogate-status-warning">
									<span class="dashicons dashicons-warning"></span>
									<?php esc_html_e( 'No readable database found. Download or upload a GeoLite2 Country .mmdb file.', 'geogate-country-blocker' ); ?>
								</div>
							<?php endif; ?>
							<p class="geogate-field-description">
								<?php
								if ( $geoip_storage_dir ) {
									/* translators: %s: directory path */
									printf( esc_html__( 'Databases are stored in: %s', 'geogate-country-blocker' ), '<code>' . esc_html( $geoip_storage_dir ) . '</code>' );
								} else {
									esc_html_e( 'Databases are stored in your WordPress uploads directory.', 'geogate-country-blocker' );
								}
								?>
							</p>
						</div>

						<div class="geogate-field-group">
							<label><?php esc_html_e( 'Download Database', 'geogate-country-blocker' ); ?></label>
							<p class="geogate-field-description">
								<?php
								printf(
									/* translators: %s: link to the official MaxMind GeoLite2 download page */
									esc_html__( 'Get the free GeoLite2 Country database from %s (a free MaxMind account is needed), then upload it below or download it here from a direct URL.', 'geogate-country-blocker' ),
									'<a href="https://dev.maxmind.com/geoip/geolite2-free-geolocation-data" target="_blank" rel="noopener noreferrer">' . esc_html__( 'MaxMind', 'geogate-country-blocker' ) . '</a>'
								);
								?>
							</p>
							<div class="geogate-custom-download">
								<input type="url" class="regular-text" id="geogate_geoip_custom_url" name="geogate_geoip_url" placeholder="https://example.com/GeoLite2-Country.mmdb" form="geogate-download-geoip-custom" />
								<button type="submit" class="button button-primary" form="geogate-download-geoip-custom">
									<?php esc_html_e( 'Download from URL', 'geogate-country-blocker' ); ?>
								</button>
							</div>
						</div>

						<div class="geogate-field-group">
							<label><?php esc_html_e( 'Upload Database', 'geogate-country-blocker' ); ?></label>
							<div class="geogate-upload-section">
								<input type="file" name="geogate_geoip_file" accept=".mmdb" form="geogate-upload-geoip" />
								<button type="submit" class="button button-primary" form="geogate-upload-geoip">
									<?php esc_html_e( 'Upload & Use Database', 'geogate-country-blocker' ); ?>
								</button>
							</div>
						</div>
					</div>
				</div>

				<!-- Block Page Card -->
				<div class="geogate-settings-card">
					<div class="geogate-card-header">
						<h2><?php esc_html_e( 'Block Page', 'geogate-country-blocker' ); ?></h2>
					</div>
					<div class="geogate-card-content">
						<div class="geogate-field-group">
							<label for="geogate_block_page_title"><?php esc_html_e( 'Page Title', 'geogate-country-blocker' ); ?></label>
							<input type="text" class="regular-text" id="geogate_block_page_title" name="geogate_block_page_title" value="<?php echo esc_attr( $block_page_title ); ?>" placeholder="<?php esc_attr_e( 'Access Restricted', 'geogate-country-blocker' ); ?>" />
						</div>

						<div class="geogate-field-group">
							<label for="geogate_block_message"><?php esc_html_e( 'Message', 'geogate-country-blocker' ); ?></label>
							<textarea id="geogate_block_message" name="geogate_block_message" rows="3" class="large-text" placeholder="<?php esc_attr_e( 'We\'re sorry, but your location is not allowed to view this site.', 'geogate-country-blocker' ); ?>"><?php echo esc_textarea( $block_message ); ?></textarea>
							<p class="geogate-field-description">
								<?php esc_html_e( 'Available placeholders:', 'geogate-country-blocker' ); ?> <code>{ip}</code>, <code>{country_code}</code>, <code>{reason}</code>
							</p>
						</div>

						<div class="geogate-field-row">
							<div class="geogate-field-group">
								<label for="geogate_http_status_code"><?php esc_html_e( 'HTTP Status', 'geogate-country-blocker' ); ?></label>
								<select name="geogate_http_status_code" id="geogate_http_status_code" class="geogate-select">
									<option value="403" <?php selected( $http_status_code, 403 ); ?>>403 Forbidden</option>
									<option value="410" <?php selected( $http_status_code, 410 ); ?>>410 Gone</option>
									<option value="451" <?php selected( $http_status_code, 451 ); ?>>451 Unavailable for Legal Reasons</option>
								</select>
							</div>
						</div>

						<div class="geogate-field-group geogate_enable_redirect">
							<label>
								<input type="checkbox" name="geogate_enable_redirect" value="1" <?php checked( $enable_redirect ); ?> />
								<?php esc_html_e( 'Redirect blocked visitors instead of showing block page', 'geogate-country-blocker' ); ?>
							</label>
						</div>

						<div class="geogate-field-group geogate-redirect-settings">
							<label for="geogate_redirect_url"><?php esc_html_e( 'Redirect URL', 'geogate-country-blocker' ); ?></label>
							<input type="url" class="regular-text" id="geogate_redirect_url" name="geogate_redirect_url" value="<?php echo esc_attr( $redirect_url ); ?>" placeholder="https://example.com/blocked" />
						</div>

						<div class="geogate-field-group geogate-redirect-settings">
							<label for="geogate_redirect_status_code"><?php esc_html_e( 'Redirect Status', 'geogate-country-blocker' ); ?></label>
							<select name="geogate_redirect_status_code" id="geogate_redirect_status_code" class="geogate-select">
								<option value="302" <?php selected( $redirect_status, 302 ); ?>>302 Temporary Redirect</option>
								<option value="301" <?php selected( $redirect_status, 301 ); ?>>301 Permanent Redirect</option>
								<option value="307" <?php selected( $redirect_status, 307 ); ?>>307 Temporary Redirect</option>
								<option value="308" <?php selected( $redirect_status, 308 ); ?>>308 Permanent Redirect</option>
							</select>
						</div>
					</div>
				</div>

				<!-- Access Control Card -->
				<div class="geogate-settings-card">
					<div class="geogate-card-header">
						<h2><?php esc_html_e( 'Access Control', 'geogate-country-blocker' ); ?></h2>
					</div>
					<div class="geogate-card-content">
						<div class="geogate-field-group">
							<label for="geogate_secret_key"><?php esc_html_e( 'Secret Key for Temporary Access', 'geogate-country-blocker' ); ?></label>
							<input type="text" class="regular-text code" id="geogate_secret_key" name="geogate_secret_key" value="<?php echo esc_attr( $current_secret_key ); ?>" placeholder="Enter a unique secret key" />
							<p class="geogate-field-description">
								<?php /* translators: %s: example URL parameter code */ ?>
								<?php printf( esc_html__( 'Append %s to the URL to gain temporary access.', 'geogate-country-blocker' ), '<code>?<span id="geogate-secret-preview">' . esc_html( $current_secret_key ) . '</span>=1</code>' ); ?>
							</p>
						</div>

						<div class="geogate-field-group">
							<label for="geogate_blacklisted_ips"><?php esc_html_e( 'Blacklisted IP Addresses', 'geogate-country-blocker' ); ?></label>
							<input type="text" id="geogate_blacklisted_ips" name="geogate_blacklisted_ips" value="<?php echo esc_attr( is_array( get_option( 'geogate_blacklisted_ips', array() ) ) ? implode( ',', get_option( 'geogate_blacklisted_ips', array() ) ) : get_option( 'geogate_blacklisted_ips', '' ) ); ?>" placeholder="1.2.3.4, 5.6.7.8" />
							<p class="geogate-field-description"><?php esc_html_e( 'Comma-separated IPs that will be blocked regardless of country filtering.', 'geogate-country-blocker' ); ?></p>
						</div>

						<div class="geogate-field-group">
							<label for="geogate_trusted_ips"><?php esc_html_e( 'Trusted IP Addresses', 'geogate-country-blocker' ); ?></label>
							<input type="text" id="geogate_trusted_ips" name="geogate_trusted_ips" value="<?php echo esc_attr( $trusted_ips ); ?>" placeholder="1.2.3.4, 5.6.7.8" />
							<p class="geogate-field-description"><?php esc_html_e( 'Comma-separated IPs that always bypass the blocker. Useful for uptime monitors.', 'geogate-country-blocker' ); ?></p>
						</div>

						<div class="geogate-field-divider"></div>
						<h3><?php esc_html_e( 'CAPTCHA Challenge', 'geogate-country-blocker' ); ?></h3>

						<div class="geogate-field-group">
							<label>
								<input type="checkbox" name="geogate_enable_captcha" value="1" <?php checked( $captcha_enabled ); ?> />
								<?php esc_html_e( 'Enable CAPTCHA Challenge', 'geogate-country-blocker' ); ?>
							</label>
							<p class="geogate-field-description"><?php esc_html_e( 'Blocked visitors can solve a CAPTCHA to gain temporary access instead of being completely blocked.', 'geogate-country-blocker' ); ?></p>
						</div>

						<div class="geogate-field-row">
							<div class="geogate-field-group">
								<label for="geogate_captcha_provider"><?php esc_html_e( 'Provider', 'geogate-country-blocker' ); ?></label>
								<select name="geogate_captcha_provider" id="geogate_captcha_provider" class="geogate-select">
									<option value="recaptcha_v2" <?php selected( 'recaptcha_v2', $captcha_provider ); ?>>reCAPTCHA v2</option>
									<option value="recaptcha_v3" <?php selected( 'recaptcha_v3', $captcha_provider ); ?>>reCAPTCHA v3</option>
									<option value="hcaptcha" <?php selected( 'hcaptcha', $captcha_provider ); ?>>hCaptcha</option>
									<option value="turnstile" <?php selected( 'turnstile', $captcha_provider ); ?>>Cloudflare Turnstile</option>
								</select>
							</div>
							<div class="geogate-field-group">
								<label for="geogate_captcha_duration"><?php esc_html_e( 'Access Duration', 'geogate-country-blocker' ); ?></label>
								<input type="number" id="geogate_captcha_duration" name="geogate_captcha_duration" value="<?php echo esc_attr( $captcha_duration ); ?>" min="1" max="168" class="small-text" />
								<span><?php esc_html_e( 'hours', 'geogate-country-blocker' ); ?></span>
							</div>
						</div>

						<div class="geogate-field-row">
							<div class="geogate-field-group">
								<label for="geogate_captcha_site_key"><?php esc_html_e( 'Site Key', 'geogate-country-blocker' ); ?></label>
								<input type="text" id="geogate_captcha_site_key" name="geogate_captcha_site_key" value="<?php echo esc_attr( $captcha_site_key ); ?>" class="regular-text" />
							</div>
							<div class="geogate-field-group">
								<label for="geogate_captcha_secret_key"><?php esc_html_e( 'Secret Key', 'geogate-country-blocker' ); ?></label>
								<input type="password" id="geogate_captcha_secret_key" name="geogate_captcha_secret_key" value="<?php echo esc_attr( geogate_masked_secret_field_value( get_option( 'geogate_captcha_secret_key', '' ) ) ); ?>" autocomplete="off" class="regular-text" />
							</div>
						</div>

						<div class="geogate-field-group geogate-recaptcha-v3-setting" style="display: none;">
							<label for="geogate_captcha_threshold"><?php esc_html_e( 'reCAPTCHA v3 Threshold', 'geogate-country-blocker' ); ?></label>
							<input type="number" id="geogate_captcha_threshold" name="geogate_captcha_threshold" value="<?php echo esc_attr( $captcha_threshold ); ?>" min="0" max="1" step="0.1" class="small-text" />
							<p class="geogate-field-description"><?php esc_html_e( 'Score threshold (0.0 - 1.0). Lower is stricter.', 'geogate-country-blocker' ); ?></p>
						</div>
					</div>
				</div>

				<!-- Logging & Alerts Card -->
				<div class="geogate-settings-card">
					<div class="geogate-card-header">
						<h2><?php esc_html_e( 'Logging & Alerts', 'geogate-country-blocker' ); ?></h2>
					</div>
					<div class="geogate-card-content">
						<div class="geogate-field-group">
							<p class="geogate-field-description"><?php esc_html_e( 'Every blocked visit is recorded, it appears on the Live Monitor, in Block Logs and in Analytics at the same time. Use Log Retention below to control how long records are kept.', 'geogate-country-blocker' ); ?></p>
						</div>

						<div class="geogate-field-group">
							<label for="geogate_log_retention_days"><?php esc_html_e( 'Log Retention', 'geogate-country-blocker' ); ?></label>
							<input type="number" id="geogate_log_retention_days" name="geogate_log_retention_days" value="<?php echo esc_attr( $log_retention_days ); ?>" min="0" class="small-text" />
							<span><?php esc_html_e( 'days', 'geogate-country-blocker' ); ?></span>
							<p class="geogate-field-description"><?php esc_html_e( 'Entries older than this will be automatically deleted. Use 0 to keep logs forever.', 'geogate-country-blocker' ); ?></p>
						</div>

						<div class="geogate-field-divider"></div>

						<div class="geogate-field-group">
							<label>
								<input type="checkbox" name="geogate_send_email_alerts" value="1" <?php checked( true, (bool) get_option( 'geogate_send_email_alerts', false ) ); ?> />
								<?php esc_html_e( 'Enable Email Alerts', 'geogate-country-blocker' ); ?>
							</label>
						</div>

						<div class="geogate-field-group">
							<label for="geogate_alert_email"><?php esc_html_e( 'Alert Email Address', 'geogate-country-blocker' ); ?></label>
							<input type="email" id="geogate_alert_email" name="geogate_alert_email" value="<?php echo esc_attr( get_option( 'geogate_alert_email', get_option( 'admin_email' ) ) ); ?>" class="regular-text" />
						</div>
					</div>
				</div>

			</div>

			<!-- Save Button -->
			<div class="geogate-save-section">
				<?php submit_button( null, 'primary', 'submit', true, array( 'id' => 'geogate-save-button' ) ); ?>
			</div>
		</form>

		<!-- Hidden Forms for GeoIP Operations -->
		<form id="geogate-download-geoip-custom" class="geogate-hidden-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:none;" aria-hidden="true">
			<?php wp_nonce_field( 'geogate_geoip_download' ); ?>
			<input type="hidden" name="action" value="geogate_geoip_download" />
		</form>
		<form id="geogate-upload-geoip" class="geogate-hidden-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="display:none;" aria-hidden="true">
			<?php wp_nonce_field( 'geogate_geoip_upload' ); ?>
			<input type="hidden" name="action" value="geogate_geoip_upload" />
		</form>
	</div>

	<!-- Inline JavaScript -->

	<?php
}

/**
 * SHOW THE BLOCK LOGS IN THE ADMIN
 */
function geogate_block_logs_page() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'geogate_block_logs';

		geogate_cleanup_logs();

		// Check for a truncate action and validate nonce.
	if ( isset( $_GET['action'] ) && 'truncate_logs' === sanitize_key( wp_unslash( $_GET['action'] ) ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'truncate_logs' ) ) {
			$wpdb->query( "TRUNCATE TABLE $table_name" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			// The block events the monitor reads are cleared with
			// the log, so the screens cannot disagree after a clear.
			geogate_ensure_activity_tables();
			$geogate_tables = geogate_activity_tables();
			$wpdb->query( "TRUNCATE TABLE {$geogate_tables['events']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Logs have been cleared.', 'geogate-country-blocker' ) . '</p></div>';
	}

	$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
	$limit  = 20;
	$offset = ( $paged - 1 ) * $limit;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$results = $wpdb->get_results(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		// Latest first by recorded order: the row ID, not the stored
		// clock time. Rows written by older builds carry the database
		// server's time while newer rows carry the site's time, so
		// ordering by blocked_time can put a newer block below older
		// ones whenever the two clocks disagree.
			"SELECT * FROM $table_name ORDER BY id DESC LIMIT %d OFFSET %d",
			$limit,
			$offset
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$total       = $wpdb->get_var( "SELECT COUNT(*) FROM $table_name" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
	$total_pages = ceil( $total / $limit );
	?>
	<div class="wrap geogate-logs-wrap">
		<?php geogate_render_admin_header( 'logs' ); ?>
		<h1>Blocked Attempts Log</h1>
		<p class="geogate-page-intro"><?php esc_html_e( 'Every visit GeoGate has blocked, newest first. Use Clear Logs only if you want to empty this list, it does not change who is blocked.', 'geogate-country-blocker' ); ?></p>
		<p class="description">
			<?php
			$retention_days = absint( get_option( 'geogate_log_retention_days', 30 ) );
			if ( $retention_days > 0 ) {
					/* translators: %d: number of days */
					printf( esc_html__( 'Entries older than %d day(s) are removed automatically.', 'geogate-country-blocker' ), absint( $retention_days ) );
			} else {
					esc_html_e( 'Automatic log cleanup is currently disabled.', 'geogate-country-blocker' );
			}
			?>
		</p>
		<div class="geogate-logs-toolbar">
			<?php /* translators: %s: total number of blocked visits on record */ ?>
			<span class="geogate-logs-count"><?php printf( esc_html__( '%s blocked visit(s) on record', 'geogate-country-blocker' ), esc_html( number_format_i18n( (int) $total ) ) ); ?></span>
		<!-- Add a Clear Logs button -->
		<p>
			<a href="
			<?php
			echo esc_url(
				add_query_arg(
					array(
						'action'   => 'truncate_logs',
						'_wpnonce' => wp_create_nonce( 'truncate_logs' ),
					)
				)
			);
			?>
						" class="button button-secondary" onclick="return confirm('Are you sure you want to clear all logs?');">
				Clear Logs
			</a>
		</p>
		</div>
		<?php if ( $results ) : ?>
			<table class="widefat fixed striped">
				<thead>
				<tr>
					<th width="50px">ID</th>
					<th width="150px">IP</th>
					<th width="100px">Country Code</th>
					<th>Reason</th>
					<th width="200px">Time</th>
				</tr>
				</thead>
				<tbody>
				<?php foreach ( $results as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row->id ); ?></td>
						<td><code><?php echo esc_html( $row->ip ); ?></code></td>
						<td><?php echo $row->country_code ? '<span class="geogate-code-badge">' . esc_html( $row->country_code ) . '</span>' : '&mdash;'; ?></td>
						<td><?php echo esc_html( $row->reason ); ?></td>
						<td><?php echo esc_html( $row->blocked_time ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav">
					<div class="tablenav-pages">
						<?php
						// Limit pagination to a maximum of 10 buttons.
						if ( $total_pages > 10 ) {
							if ( $paged <= 6 ) {
								$start = 1;
								$end   = 10;
							} elseif ( $paged > $total_pages - 5 ) {
								$start = $total_pages - 9;
								$end   = $total_pages;
							} else {
								$start = $paged - 5;
								$end   = $paged + 4;
							}
						} else {
							$start = 1;
							$end   = $total_pages;
						}

						// Optionally, add a "Previous" button.
						if ( $paged > 1 ) {
							echo '<a class="button" href="' . esc_url(
								add_query_arg(
									array(
										'page'  => 'geogate_block_logs',
										'paged' => $paged - 1,
									)
								)
							) . '">&laquo; Prev</a> ';
						}

						for ( $i = $start; $i <= $end; $i++ ) {
							$class = ( $i == $paged ) ? ' class="button button-primary disabled"' : ' class="button"';
							echo '<a' . wp_kses_post( $class ) . ' href="' . esc_url(
								add_query_arg(
									array(
										'page'  => 'geogate_block_logs',
										'paged' => $i,
									)
								)
							) . '">' . esc_html( $i ) . '</a> ';
						}

						// Optionally, add a "Next" button.
						if ( $paged < $total_pages ) {
							echo '<a class="button" href="' . esc_url(
								add_query_arg(
									array(
										'page'  => 'geogate_block_logs',
										'paged' => $paged + 1,
									)
								)
							) . '">Next &raquo;</a>';
						}
						?>
					</div>
				</div>
			<?php endif; ?>
		<?php else : ?>
			<div class="geogate-empty-panel">
				<p class="geogate-empty-title"><?php esc_html_e( 'No one has been blocked yet', 'geogate-country-blocker' ); ?></p>
				<p><?php esc_html_e( 'When GeoGate blocks a visit, it will be listed here with the visitor\'s IP address, country and the reason for the block.', 'geogate-country-blocker' ); ?></p>
			</div>
		<?php endif; ?>
	</div>
	<?php
}


/**
 * REAL-TIME ACTIVITY MONITOR
 */

/**
 * Table names for the monitor's recorded activity data.
 */
function geogate_activity_tables() {
	global $wpdb;

	return array(
		'visitors' => $wpdb->prefix . 'geogate_activity_visitors',
		'daily'    => $wpdb->prefix . 'geogate_daily_visitors',
		'requests' => $wpdb->prefix . 'geogate_request_buckets',
		'events'   => $wpdb->prefix . 'geogate_block_events',
		'logs'     => $wpdb->prefix . 'geogate_block_logs',
	);
}

/**
 * Create the permanent block-log table if it is missing (it can go
 * missing after a partial migration or a manual table clean-up);
 * CREATE TABLE IF NOT EXISTS leaves an existing table untouched.
 */
function geogate_ensure_block_log_table() {
	global $wpdb;
	$table_name      = $wpdb->prefix . 'geogate_block_logs';
	$charset_collate = $wpdb->get_charset_collate();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$wpdb->query(
		"CREATE TABLE IF NOT EXISTS $table_name (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		ip varchar(100) NOT NULL,
		country_code varchar(10) NOT NULL,
		blocked_time datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
		reason varchar(255) DEFAULT '' NOT NULL,
		PRIMARY KEY (id),
		KEY blocked_time (blocked_time)
	) $charset_collate;"
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
}

/**
 * Create the activity and block-event tables when needed and import
 * the previous records once, so updating the plugin does not lose the
 * visitors, requests and blocks that were already recorded.
 *
 * The monitor's numbers are only ever read back from these tables
 * (and, for all-time rankings, from the block log), nothing is
 * estimated or kept in a single read-modify-write transient, where
 * simultaneous visits could overwrite each other's counts.
 */
function geogate_ensure_activity_tables() {
	static $ensured_for = null;

	$schema = (int) get_option( 'geogate_activity_schema_version', 0 );
	if ( null !== $ensured_for && $ensured_for === $schema && $schema >= 3 ) {
		return;
	}
	if ( $schema >= 3 ) {
		$ensured_for = $schema;
		return;
	}

	global $wpdb;
	$tables          = geogate_activity_tables();
	$charset_collate = $wpdb->get_charset_collate();

	$ok = true;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$ok = false !== $wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$tables['visitors']} (
		ip varchar(100) NOT NULL,
		country_code varchar(5) NOT NULL DEFAULT '',
		country_name varchar(100) NOT NULL DEFAULT '',
		first_seen datetime NOT NULL,
		last_seen datetime NOT NULL,
		first_timestamp bigint(20) unsigned NOT NULL DEFAULT 0,
		last_timestamp bigint(20) unsigned NOT NULL DEFAULT 0,
		requests bigint(20) unsigned NOT NULL DEFAULT 0,
		request_uri text NOT NULL,
		method varchar(10) NOT NULL DEFAULT '',
		user_agent varchar(100) NOT NULL DEFAULT '',
		PRIMARY KEY (ip),
		KEY last_timestamp (last_timestamp)
	) $charset_collate;"
	) && $ok;
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$ok = false !== $wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$tables['daily']} (
		visit_date date NOT NULL,
		ip_hash char(32) NOT NULL,
		first_seen datetime NOT NULL,
		PRIMARY KEY (visit_date, ip_hash),
		KEY visit_date (visit_date)
	) $charset_collate;"
	) && $ok;
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$ok = false !== $wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$tables['requests']} (
		bucket_timestamp bigint(20) unsigned NOT NULL,
		requests bigint(20) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (bucket_timestamp)
	) $charset_collate;"
	) && $ok;
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	// Block events: one row per block, written at the moment the block
	// happens and stamped with a Unix timestamp. The live monitor reads
	// these (not the permanent log), so a block always shows there.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$ok = false !== $wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$tables['events']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		log_id bigint(20) unsigned DEFAULT NULL,
		ip varchar(100) NOT NULL,
		country_code varchar(5) NOT NULL DEFAULT '',
		reason varchar(255) NOT NULL DEFAULT '',
		event_time datetime NOT NULL,
		event_timestamp bigint(20) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (id),
		UNIQUE KEY log_id (log_id),
		KEY event_timestamp (event_timestamp),
		KEY ip (ip)
	) $charset_collate;"
	) && $ok;
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	if ( ! $ok ) {
		return;
	}

	geogate_ensure_block_log_table();

	// One-time import of the records the transient-based monitor kept.
	if ( 1 !== (int) get_option( 'geogate_activity_imported', 0 ) ) {
		$legacy = get_transient( 'geogate_live_activity' );
		if ( is_array( $legacy ) ) {
			if ( isset( $legacy['visitors'] ) && is_array( $legacy['visitors'] ) ) {
				foreach ( $legacy['visitors'] as $v ) {
					if ( ! isset( $v['ip'], $v['timestamp'] ) ) {
						continue;
					}
					$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes to the plugin's own custom table; there is no core API for it.
						$tables['visitors'],
						array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table for the plugin's own visitor and block records, there is no core API for it.
						'ip'              => $v['ip'],
						'country_code'    => isset( $v['country_code'] ) ? $v['country_code'] : '',
						'country_name'    => isset( $v['country_name'] ) ? $v['country_name'] : '',
						'first_seen'      => isset( $v['first_seen'] ) ? $v['first_seen'] : current_time( 'mysql' ),
						'last_seen'       => isset( $v['last_seen'] ) ? $v['last_seen'] : current_time( 'mysql' ),
						'first_timestamp' => isset( $v['first_timestamp'] ) ? (int) $v['first_timestamp'] : (int) $v['timestamp'],
						'last_timestamp'  => (int) $v['timestamp'],
						'requests'        => isset( $v['requests'] ) ? (int) $v['requests'] : 1,
						'request_uri'     => isset( $v['request_uri'] ) ? $v['request_uri'] : '',
						'method'          => isset( $v['method'] ) ? $v['method'] : '',
						'user_agent'      => isset( $v['user_agent'] ) ? $v['user_agent'] : '',
						)
					);
				}
			}
			if ( isset( $legacy['request_times'] ) && is_array( $legacy['request_times'] ) ) {
				$buckets = array();
				foreach ( $legacy['request_times'] as $rt ) {
					$rt             = (int) $rt;
					$buckets[ $rt ] = isset( $buckets[ $rt ] ) ? $buckets[ $rt ] + 1 : 1;
				}
				foreach ( $buckets as $bucket_ts => $bucket_count ) {
					$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes to the plugin's own custom table; there is no core API for it.
						$tables['requests'],
						array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table for the plugin's own visitor and block records, there is no core API for it.
						'bucket_timestamp' => $bucket_ts,
						'requests'         => $bucket_count,
						)
					);
				}
			}
		}

		$daily = get_option( 'geogate_today_visitors', array() );
		if ( is_array( $daily ) && isset( $daily['date'], $daily['ips'] ) && is_array( $daily['ips'] ) ) {
			foreach ( $daily['ips'] as $ip_hash ) {
				if ( is_string( $ip_hash ) && 32 === strlen( $ip_hash ) ) {
					$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes to the plugin's own custom table; there is no core API for it.
						$tables['daily'],
						array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table for the plugin's own visitor and block records, there is no core API for it.
						'visit_date' => $daily['date'],
						'ip_hash'    => $ip_hash,
						'first_seen' => current_time( 'mysql' ),
						)
					);
				}
			}
		}

		update_option( 'geogate_activity_imported', 1, false );
	}

	// One-time import of the last day's logged blocks as block events,
	// so the monitor's Today Blocks and Recent Blocks do not restart
	// from zero on the day of the update.
	if ( 1 !== (int) get_option( 'geogate_block_events_imported', 0 ) ) {
		$tz        = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$cutoff_ts = time() - DAY_IN_SECONDS - HOUR_IN_SECONDS;
		$cutoff    = ( new DateTimeImmutable( '@' . $cutoff_ts ) )->setTimezone( $tz )->format( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
				"SELECT id, ip, country_code, reason, blocked_time FROM {$tables['logs']} WHERE blocked_time >= %s ORDER BY id ASC",
				$cutoff
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( is_object( $row ) ) {
					$row = get_object_vars( $row );
				}
				if ( ! isset( $row['blocked_time'], $row['ip'] ) ) {
					continue;
				}
				$ts = ( new DateTimeImmutable( $row['blocked_time'], $tz ) )->getTimestamp();
				if ( $ts < $cutoff_ts || $ts > time() + 300 ) {
					continue;
				}
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
				$wpdb->query(
					$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
						"INSERT IGNORE INTO {$tables['events']} (log_id, ip, country_code, reason, event_time, event_timestamp) VALUES (%d, %s, %s, %s, %s, %d)",
						(int) $row['id'],
						$row['ip'],
						isset( $row['country_code'] ) ? $row['country_code'] : '',
						isset( $row['reason'] ) ? $row['reason'] : '',
						$row['blocked_time'],
						$ts
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
			}
		}
		update_option( 'geogate_block_events_imported', 1, false );
	}

	// One-time backfill: blocks recorded as events only, while the
	// old Enable Logging switch was off (possible in 3.3.2–3.3.3),
	// have no log row, so Block Logs and Analytics never showed them.
	// Copy them into the permanent log and link them, so every page
	// shows the same records.
	if ( 1 !== (int) get_option( 'geogate_block_events_backfilled', 0 ) ) {
		$orphans = $wpdb->get_results( "SELECT id, ip, country_code, reason, event_time FROM {$tables['events']} WHERE log_id IS NULL OR log_id = 0 ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
		if ( is_array( $orphans ) ) {
			foreach ( $orphans as $orphan ) {
				if ( is_object( $orphan ) ) {
					$orphan = get_object_vars( $orphan );
				}
				if ( ! isset( $orphan['id'], $orphan['ip'], $orphan['event_time'] ) ) {
					continue;
				}
				$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes to the plugin's own custom table; there is no core API for it.
					$tables['logs'],
					array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table for the plugin's own visitor and block records, there is no core API for it.
					'ip'           => $orphan['ip'],
					'country_code' => isset( $orphan['country_code'] ) ? $orphan['country_code'] : '',
					'blocked_time' => $orphan['event_time'],
					'reason'       => isset( $orphan['reason'] ) ? $orphan['reason'] : '',
					),
					array( '%s', '%s', '%s', '%s' )
				);
				if ( false !== $inserted && (int) $wpdb->insert_id > 0 ) {
					$wpdb->update( $tables['events'], array( 'log_id' => (int) $wpdb->insert_id ), array( 'id' => (int) $orphan['id'] ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table for the plugin's own visitor and block records, there is no core API for it.
				}
			}
		}
		update_option( 'geogate_block_events_backfilled', 1, false );
	}

	update_option( 'geogate_activity_schema_version', 3, false );
	$ensured_for = 3;
}

/**
 * Track visitor for real-time monitoring.
 * Runs on every page load to update visitor activity.
 */
function geogate_track_visitor_activity() {
	// Don't track admin users in the monitor (optional).
	if ( current_user_can( 'manage_options' ) ) {
		return;
	}

	// wp-cron runs are the site talking to itself, not a visitor.
	if ( defined( 'DOING_WP_CRON' ) && DOING_WP_CRON ) {
		return;
	}

	$ip = geogate_get_visitor_ip();

	if ( 'unknown' === $ip ) {
		return;
	}

	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

	// Cron hits can also arrive as ordinary requests to /wp-cron.php.
	$request_path = strtok( $request_uri, '?' );
	if ( $request_path && '/wp-cron.php' === substr( $request_path, -12 ) ) {
		return;
	}

	geogate_ensure_activity_tables();

	global $wpdb;
	$tables = geogate_activity_tables();

	$timestamp    = time();
	$current_time = current_time( 'mysql' );
	$method       = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
	$user_agent   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 100 ) : '';

	// A visitor counts as the same active visitor while their last visit
	// is less than 5 minutes old, the same rule the monitor displays.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$existing = $wpdb->get_row(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"SELECT country_code, country_name, last_timestamp FROM {$tables['visitors']} WHERE ip = %s",
			$ip
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	if ( is_object( $existing ) ) {
		$existing = get_object_vars( $existing );
	}
	$is_active = is_array( $existing ) && isset( $existing['last_timestamp'] ) && ( $timestamp - (int) $existing['last_timestamp'] ) < 300;

	if ( $is_active && ! empty( $existing['country_code'] ) ) {
		$country_code = $existing['country_code'];
		$country_name = isset( $existing['country_name'] ) ? $existing['country_name'] : geogate_get_country_name( $country_code );
	} else {
		// New (or newly active again) visitor: resolve the country
		// once, through the shared resolver the blocker also uses.
		$country_code = geogate_resolve_country_code_for_ip( $ip );
		$country_name = geogate_get_country_name( $country_code );
		$country_code = $country_code ?: 'XX';
		$country_name = $country_name ?: 'Unknown';
	}

	// One atomic upsert per visit: simultaneous visits cannot overwrite
	// each other's request counts. The last_timestamp assignment stays
	// last so every IF() above it still sees the previous visit's time:
	// a stale row starts a fresh session (requests back to 1, first-seen
	// and country replaced), an active row keeps them.
	$stale_at = $timestamp - 300;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$wpdb->query(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"INSERT INTO {$tables['visitors']} (ip, country_code, country_name, first_seen, last_seen, first_timestamp, last_timestamp, requests, request_uri, method, user_agent)
		VALUES (%s, %s, %s, %s, %s, %d, %d, 1, %s, %s, %s)
		ON DUPLICATE KEY UPDATE
			requests = IF(last_timestamp <= %d, 1, requests + 1),
			first_seen = IF(last_timestamp <= %d, VALUES(first_seen), first_seen),
			first_timestamp = IF(last_timestamp <= %d, VALUES(first_timestamp), first_timestamp),
			country_code = IF(last_timestamp <= %d, VALUES(country_code), country_code),
			country_name = IF(last_timestamp <= %d, VALUES(country_name), country_name),
			request_uri = VALUES(request_uri),
			method = VALUES(method),
			user_agent = VALUES(user_agent),
			last_seen = VALUES(last_seen),
			last_timestamp = VALUES(last_timestamp)",
			$ip,
			$country_code,
			$country_name,
			$current_time,
			$current_time,
			$timestamp,
			$timestamp,
			$request_uri,
			$method,
			$user_agent,
			$stale_at,
			$stale_at,
			$stale_at,
			$stale_at,
			$stale_at
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Today Visitors: one row per (day, visitor), the primary key makes
	// a repeat visit the same row, so the count is the real number of
	// different visitors today and cannot be lost or double-counted.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$wpdb->query(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"INSERT IGNORE INTO {$tables['daily']} (visit_date, ip_hash, first_seen) VALUES (%s, %s, %s)",
			current_time( 'Y-m-d' ),
			md5( $ip ),
			$current_time
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Requests/Min: one atomic counter row per second.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$wpdb->query(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"INSERT INTO {$tables['requests']} (bucket_timestamp, requests) VALUES (%d, 1)
		ON DUPLICATE KEY UPDATE requests = requests + 1",
			$timestamp
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Throttled tidy-up: drop rows that can no longer be displayed.
	if ( false === get_transient( 'geogate_activity_cleanup' ) ) {
		set_transient( 'geogate_activity_cleanup', $timestamp, 5 * MINUTE_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['visitors']} WHERE last_timestamp <= %d", $stale_at ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['requests']} WHERE bucket_timestamp <= %d", $timestamp - 120 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['daily']} WHERE visit_date < %s", current_time( 'Y-m-d' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
	}
}
add_action( 'init', 'geogate_track_visitor_activity', 5 ); // Run early but after plugins loaded.

/**
 * Record a block for the live monitor.
 * Hook into the blocking process.
 */
function geogate_record_live_block( $ip, $country_code, $reason ) {
	// Blocks are written as block events by geogate_record_block() at
	// the moment they happen (see geogate_write_block_event), and the
	// monitor reads those events. This hook is kept so existing
	// integrations keep working; it deliberately does not keep
	// another, separate copy of the block.
	return;
}
add_action( 'geogate_block_recorded', 'geogate_record_live_block', 10, 3 );

/**
 * Hook to trigger block recording after a block is logged.
 */
function geogate_trigger_block_record_hook( $ip, $country_code, $reason, $send_email_alerts, $alert_email ) {
	do_action( 'geogate_block_recorded', $ip, $country_code, $reason );
}
add_action( 'geogate_record_block', 'geogate_trigger_block_record_hook', 10, 5 );

/**
 * AJAX handler for getting live monitor data.
 */
function geogate_get_live_monitor_data() {
	check_ajax_referer( 'geogate_live_monitor_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Permission denied' ) );
	}

	geogate_ensure_activity_tables();

	global $wpdb;
	$tables     = geogate_activity_tables();
	$table_name = $wpdb->prefix . 'geogate_block_logs';
	$now        = time();
	$tz         = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );

	// Active visitors: the recorded rows whose last visit is inside the
	// 5-minute window, newest first.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$visitor_rows = $wpdb->get_results(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"SELECT ip, country_code, country_name, first_seen, last_seen, first_timestamp, last_timestamp, requests, request_uri, method, user_agent
		FROM {$tables['visitors']}
		WHERE last_timestamp > %d
		ORDER BY last_timestamp DESC",
			$now - 300
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Which visitors have also been blocked in the last 5 minutes,
	// the monitor marks them, so a visitor who is being blocked is
	// never mistaken for an allowed one.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$blocked_rows = $wpdb->get_results(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"SELECT DISTINCT ip FROM {$tables['events']} WHERE event_timestamp >= %d",
			$now - 300
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$blocked_ips = array();
	if ( is_array( $blocked_rows ) ) {
		foreach ( $blocked_rows as $blocked_row ) {
			if ( is_object( $blocked_row ) ) {
				$blocked_row = get_object_vars( $blocked_row );
			}
			if ( isset( $blocked_row['ip'] ) ) {
				$blocked_ips[] = $blocked_row['ip'];
			}
		}
	}

	$visitors = array();
	if ( is_array( $visitor_rows ) ) {
		foreach ( $visitor_rows as $row ) {
			if ( is_object( $row ) ) {
				$row = get_object_vars( $row );
			}
			$visitors[] = array(
				'ip'              => $row['ip'],
				'country_code'    => $row['country_code'],
				'country_name'    => isset( $row['country_name'] ) ? $row['country_name'] : geogate_get_country_name( $row['country_code'] ),
				'first_seen'      => $row['first_seen'],
				'last_seen'       => $row['last_seen'],
				'timestamp'       => (int) $row['last_timestamp'],
				'first_timestamp' => (int) $row['first_timestamp'],
				'requests'        => (int) $row['requests'],
				'user_agent'      => $row['user_agent'],
				'request_uri'     => $row['request_uri'],
				'method'          => $row['method'],
				'blocked'         => in_array( $row['ip'], $blocked_ips, true ),
			);
		}
	}

	// Today Visitors: the day's unique-visitor rows.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$today_visitors = $wpdb->get_var(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"SELECT COUNT(*) FROM {$tables['daily']} WHERE visit_date = %s",
			current_time( 'Y-m-d' )
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Requests in the last 60 seconds: the per-second recorded counters.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$requests_last_minute = $wpdb->get_var(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own visitor and block records, there is no core API for it.
			"SELECT COALESCE(SUM(requests), 0) FROM {$tables['requests']} WHERE bucket_timestamp > %d",
			$now - 60
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Today Blocks and Recent Blocks read the block events: every
	// block is written there at the moment it happens and stamped
	// with a Unix timestamp, so a block that just happened always
	// appears here, it cannot be hidden by the permanent log's
	// on/off setting, by log clean-up, or by a timezone difference
	// between the site's clock and the database's clock.
	$events_table   = $tables['events'];
	$today_start_ts = ( new DateTimeImmutable( 'today', $tz ) )->getTimestamp();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$today_blocks = $wpdb->get_var(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
			"SELECT COUNT(*) FROM {$events_table} WHERE event_timestamp >= %d",
			$today_start_ts
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$hour_ago_ts = $now - 3600;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$blocks_total = $wpdb->get_var(
		$wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
			"SELECT COUNT(*) FROM {$events_table} WHERE event_timestamp >= %d",
			$hour_ago_ts
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$recent_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare(
			"SELECT id, ip, country_code, reason, event_time, event_timestamp FROM {$events_table} WHERE event_timestamp >= %d ORDER BY event_timestamp DESC, id DESC LIMIT 20",
			$hour_ago_ts
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$recent_blocks = array();
	if ( is_array( $recent_rows ) ) {
		foreach ( $recent_rows as $row ) {
			if ( is_object( $row ) ) {
				$row = get_object_vars( $row );
			}
			$recent_blocks[] = array(
				'id'           => isset( $row['id'] ) ? (int) $row['id'] : 0,
				'ip'           => $row['ip'],
				'country_code' => $row['country_code'],
				'country_name' => geogate_get_country_name( $row['country_code'] ),
				'reason'       => $row['reason'],
				'timestamp'    => (int) $row['event_timestamp'],
				'time'         => $row['event_time'],
				'user_agent'   => '',
			);
		}
	}

	// Top blocked countries, all time. '' and 'XX' are not countries, so
	// they are not ranked here (their blocks still count in the totals).
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$top_countries_all_time = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		"SELECT country_code, COUNT(*) as count FROM $table_name WHERE country_code != '' AND country_code != 'XX' GROUP BY country_code ORDER BY count DESC, country_code ASC LIMIT 10",
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	if ( is_array( $top_countries_all_time ) ) {
		foreach ( $top_countries_all_time as &$top_row ) {
			if ( is_object( $top_row ) ) {
				$top_row = get_object_vars( $top_row );
			}
			$top_row['count'] = (int) $top_row['count'];
		}
		unset( $top_row );
	}

	wp_send_json_success(
		array(
			'visitors'             => $visitors,
			'blocks'               => $recent_blocks,
			'blocks_total'         => (int) $blocks_total,
			'requests_last_minute' => (int) $requests_last_minute,
			'top_countries'        => $top_countries_all_time,
			'statistics'           => array(
				'today_visitors' => (int) $today_visitors,
				'today_blocks'   => (int) $today_blocks,
				'active_now'     => count( $visitors ),
			),
		)
	);
}
add_action( 'wp_ajax_geogate_get_live_monitor_data', 'geogate_get_live_monitor_data' );

/**
 * Get country name from code.
 */
function geogate_get_country_name( $code ) {
	if ( empty( $code ) || 'XX' === $code ) {
		return 'Unknown';
	}

	$countries = geogate_get_countries();
	return isset( $countries[ $code ] ) ? $countries[ $code ] : $code;
}

/**
 * Returns the two-letter country code for badge-style display.
 *
 * Earlier versions returned a flag emoji; GeoGate's interface uses clean
 * code badges instead, so this now returns the plain code. It is kept
 * under its original name so any existing calls keep working.
 */
function geogate_get_country_flag( $code ) {
	if ( empty( $code ) || strlen( $code ) !== 2 ) {
		return '';
	}

	return strtoupper( $code );
}

/**
 * Render the Real-Time Activity Monitor page.
 */
function geogate_live_monitor_page() {
	?>
	<div class="wrap geogate-live-monitor-wrap">
		<?php geogate_render_admin_header( 'monitor' ); ?>
		<h1>
			<?php esc_html_e( 'Real-Time Activity Monitor', 'geogate-country-blocker' ); ?>
			<span class="geogate-live-indicator">
				<span class="geogate-live-dot"></span>
				<span class="geogate-live-text">LIVE</span>
			</span>
		</h1>

		<!-- Statistics Cards -->
		<div class="geogate-monitor-stats">
			<div class="geogate-stat-card geogate-stat-active">
				<div class="geogate-stat-content">
					<div class="geogate-stat-value" id="geogate-active-now">-</div>
					<div class="geogate-stat-label"><?php esc_html_e( 'Active Now', 'geogate-country-blocker' ); ?></div>
					<div class="geogate-stat-sub"><?php esc_html_e( 'Seen in the last 5 minutes', 'geogate-country-blocker' ); ?></div>
				</div>
			</div>
			<div class="geogate-stat-card geogate-stat-visitors">
				<div class="geogate-stat-content">
					<div class="geogate-stat-value" id="geogate-today-visitors">-</div>
					<div class="geogate-stat-label"><?php esc_html_e( 'Today Visitors', 'geogate-country-blocker' ); ?></div>
					<div class="geogate-stat-sub"><?php esc_html_e( 'Different visitors since midnight', 'geogate-country-blocker' ); ?></div>
				</div>
			</div>
			<div class="geogate-stat-card geogate-stat-blocks">
				<div class="geogate-stat-content">
					<div class="geogate-stat-value" id="geogate-today-blocks">-</div>
					<div class="geogate-stat-label"><?php esc_html_e( 'Today Blocks', 'geogate-country-blocker' ); ?></div>
					<div class="geogate-stat-sub"><?php esc_html_e( 'Blocked visits since midnight', 'geogate-country-blocker' ); ?></div>
				</div>
			</div>
			<div class="geogate-stat-card geogate-stat-requests">
				<div class="geogate-stat-content">
					<div class="geogate-stat-value" id="geogate-requests-per-minute">-</div>
					<div class="geogate-stat-label"><?php esc_html_e( 'Requests/Min', 'geogate-country-blocker' ); ?></div>
					<div class="geogate-stat-sub"><?php esc_html_e( 'Requests in the last minute', 'geogate-country-blocker' ); ?></div>
				</div>
			</div>
		</div>

		<!-- Monitor Grid -->
		<div class="geogate-monitor-grid">
			<!-- Active Visitors Table -->
			<div class="geogate-monitor-panel">
				<div class="geogate-panel-header">
					<h2><?php esc_html_e( 'Active Visitors (Last 5 min)', 'geogate-country-blocker' ); ?></h2>
					<span class="geogate-panel-count" id="geogate-visitor-count">-</span>
				</div>
				<div class="geogate-panel-content">
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'IP', 'geogate-country-blocker' ); ?></th>
								<th><?php esc_html_e( 'Country', 'geogate-country-blocker' ); ?></th>
								<th><?php esc_html_e( 'Requests', 'geogate-country-blocker' ); ?></th>
								<th><?php esc_html_e( 'Last Seen', 'geogate-country-blocker' ); ?></th>
								<th><?php esc_html_e( 'Page', 'geogate-country-blocker' ); ?></th>
							</tr>
						</thead>
						<tbody id="geogate-visitors-table">
							<tr><td colspan="5" class="geogate-loading-row"><?php esc_html_e( 'Loading...', 'geogate-country-blocker' ); ?></td></tr>
						</tbody>
					</table>
				</div>
			</div>

			<!-- Recent Blocks Table -->
			<div class="geogate-monitor-panel">
				<div class="geogate-panel-header">
					<h2><?php esc_html_e( 'Recent Blocks (Last hour)', 'geogate-country-blocker' ); ?></h2>
					<span class="geogate-panel-count geogate-panel-count-warning" id="geogate-block-count">-</span>
				</div>
				<div class="geogate-panel-content">
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'IP', 'geogate-country-blocker' ); ?></th>
								<th><?php esc_html_e( 'Country', 'geogate-country-blocker' ); ?></th>
								<th><?php esc_html_e( 'Reason', 'geogate-country-blocker' ); ?></th>
								<th><?php esc_html_e( 'Time', 'geogate-country-blocker' ); ?></th>
							</tr>
						</thead>
						<tbody id="geogate-blocks-table">
							<tr><td colspan="4" class="geogate-loading-row"><?php esc_html_e( 'Loading...', 'geogate-country-blocker' ); ?></td></tr>
						</tbody>
					</table>
				</div>
			</div>

			<!-- World Map / Country Summary -->
			<div class="geogate-monitor-panel geogate-panel-full">
				<div class="geogate-panel-header">
					<h2><?php esc_html_e( 'Top Blocked Countries (All Time)', 'geogate-country-blocker' ); ?></h2>
				</div>
				<div class="geogate-panel-content">
					<div id="geogate-countries-chart" class="geogate-countries-list">
						<?php esc_html_e( 'Loading...', 'geogate-country-blocker' ); ?>
					</div>
				</div>
			</div>
		</div>

		<!-- Activity Feed -->
		<div class="geogate-monitor-panel geogate-panel-full">
			<div class="geogate-panel-header">
				<h2><?php esc_html_e( 'Live Activity Feed', 'geogate-country-blocker' ); ?></h2>
				<button type="button" class="button button-small" id="geogate-clear-feed"><?php esc_html_e( 'Clear Feed', 'geogate-country-blocker' ); ?></button>
			</div>
			<div class="geogate-panel-content">
				<div id="geogate-activity-feed" class="geogate-activity-feed">
					<div class="geogate-feed-placeholder"><?php esc_html_e( 'Waiting for activity...', 'geogate-country-blocker' ); ?></div>
				</div>
			</div>
		</div>
	</div>


	<?php
}


/**
 * CAPTCHA CHALLENGE SYSTEM
 */

/**
 * Check if an IP has passed the CAPTCHA challenge.
 */
function geogate_is_captcha_verified( $ip ) {
	$verified_ips = get_transient( 'geogate_captcha_verified_ips' );
	return is_array( $verified_ips ) && in_array( $ip, $verified_ips, true );
}

/**
 * Add an IP to the CAPTCHA verified list.
 */
function geogate_add_captcha_verified_ip( $ip ) {
	$verified_ips = get_transient( 'geogate_captcha_verified_ips' );
	if ( ! is_array( $verified_ips ) ) {
		$verified_ips = array();
	}

	if ( ! in_array( $ip, $verified_ips, true ) ) {
		$verified_ips[] = $ip;
	}

	$duration   = intval( get_option( 'geogate_captcha_duration', 24 ) );
	$expiration = $duration * HOUR_IN_SECONDS;

	set_transient( 'geogate_captcha_verified_ips', $verified_ips, $expiration );
}

/**
 * AJAX handler for CAPTCHA verification.
 */
function geogate_verify_captcha_challenge() {
	check_ajax_referer( 'geogate_captcha_nonce', 'nonce' );

	$provider   = get_option( 'geogate_captcha_provider', 'recaptcha_v2' );
	$secret_key = get_option( 'geogate_captcha_secret_key', '' );

	if ( empty( $secret_key ) ) {
		wp_send_json_error( array( 'message' => __( 'CAPTCHA not configured.', 'geogate-country-blocker' ) ) );
	}

	$captcha_response = isset( $_POST['captcha_response'] ) ? sanitize_text_field( wp_unslash( $_POST['captcha_response'] ) ) : '';

	if ( empty( $captcha_response ) ) {
		wp_send_json_error( array( 'message' => __( 'Please complete the CAPTCHA.', 'geogate-country-blocker' ) ) );
	}

	$verified      = false;
	$error_message = '';

	switch ( $provider ) {
		case 'recaptcha_v2':
		case 'recaptcha_v3':
			$response = wp_remote_post(
				'https://www.google.com/recaptcha/api/siteverify',
				array(
					'body'    => array(
						'secret'   => $secret_key,
						'response' => $captcha_response,
						'remoteip' => geogate_get_visitor_ip(),
					),
					'timeout' => 10,
				)
			);

			if ( is_wp_error( $response ) ) {
				$error_message = __( 'Failed to verify CAPTCHA.', 'geogate-country-blocker' );
			} else {
				$body = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( isset( $body['success'] ) && $body['success'] ) {
					if ( 'recaptcha_v3' === $provider ) {
						$threshold = floatval( get_option( 'geogate_captcha_threshold', 0.5 ) );
						$score     = isset( $body['score'] ) ? floatval( $body['score'] ) : 0;
						if ( $score >= $threshold ) {
							$verified = true;
						} else {
							$error_message = __( 'Verification failed. Please try again.', 'geogate-country-blocker' );
						}
					} else {
						$verified = true;
					}
				} else {
					$error_message = __( 'CAPTCHA verification failed.', 'geogate-country-blocker' );
				}
			}
			break;

		case 'hcaptcha':
			$response = wp_remote_post(
				'https://api.hcaptcha.com/siteverify',
				array(
					'body'    => array(
						'secret'   => $secret_key,
						'response' => $captcha_response,
						'remoteip' => geogate_get_visitor_ip(),
					),
					'timeout' => 10,
				)
			);

			if ( is_wp_error( $response ) ) {
				$error_message = __( 'Failed to verify CAPTCHA.', 'geogate-country-blocker' );
			} else {
				$body = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( isset( $body['success'] ) && $body['success'] ) {
					$verified = true;
				} else {
					$error_message = __( 'CAPTCHA verification failed.', 'geogate-country-blocker' );
				}
			}
			break;

		case 'turnstile':
			$response = wp_remote_post(
				'https://challenges.cloudflare.com/turnstile/v0/siteverify', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Server-side verification endpoint of the CAPTCHA service the admin enabled; documented in the readme (External services).
				array( // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Server-side verification endpoint for the Turnstile challenge the admin enabled; documented in the readme (External services). No assets are loaded from it.
				'body'    => array(
					'secret'   => $secret_key,
					'response' => $captcha_response,
					'remoteip' => geogate_get_visitor_ip(),
				),
				'timeout' => 10,
				)
			);

			if ( is_wp_error( $response ) ) {
				$error_message = __( 'Failed to verify CAPTCHA.', 'geogate-country-blocker' );
			} else {
				$body = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( isset( $body['success'] ) && $body['success'] ) {
					$verified = true;
				} else {
					$error_message = __( 'CAPTCHA verification failed.', 'geogate-country-blocker' );
				}
			}
			break;
	}

	if ( $verified ) {
		$ip = geogate_get_visitor_ip();
		geogate_add_captcha_verified_ip( $ip );
		wp_send_json_success(
			array(
				'message'  => __( 'Verification successful! Redirecting...', 'geogate-country-blocker' ),
				'redirect' => home_url( '/' ),
			)
		);
	} else {
		wp_send_json_error( array( 'message' => $error_message ) );
	}
}
add_action( 'wp_ajax_geogate_verify_captcha', 'geogate_verify_captcha_challenge' );
add_action( 'wp_ajax_nopriv_geogate_verify_captcha', 'geogate_verify_captcha_challenge' );

/**
 * Get visitor IP address (centralized function).
 */
function geogate_get_visitor_ip() {
	if ( function_exists( 'wp_http_get_original_ip' ) ) {
		$ip = wp_http_get_original_ip();
	} else {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	}

	// One canonical written form, so the same visitor is the same
	// string in the tracker, the blocker, the logs and the events.
	$canonical = is_string( $ip ) ? geogate_canonical_ip( $ip ) : '';
	return '' !== $canonical ? $canonical : 'unknown';
}

/**
 * Adds async and defer to the CAPTCHA provider script on the
 * standalone challenge page (it used to be a hard-coded tag with
 * those attributes, and the provider script must not block the page).
 */
function geogate_captcha_provider_script_tag( $tag, $handle, $src ) {
	if ( 'geogate-captcha-provider' === $handle ) {
		$tag = str_replace( '<script ', '<script async defer ', $tag );
	}
	return $tag;
}

/**
 * Show CAPTCHA challenge page.
 */
function geogate_show_captcha_challenge( $context = array() ) {
	$provider = get_option( 'geogate_captcha_provider', 'recaptcha_v2' );
	$site_key = get_option( 'geogate_captcha_site_key', '' );

	if ( empty( $site_key ) ) {
		geogate_show_block_page( $context );
		return;
	}

	// Get scripts based on provider.
	$script_url = '';

	switch ( $provider ) {
		case 'recaptcha_v2':
			$script_url = 'https://www.google.com/recaptcha/api.js';
			break;
		case 'recaptcha_v3':
			$script_url = 'https://www.google.com/recaptcha/api.js?render=' . rawurlencode( $site_key );
			break;
		case 'hcaptcha':
			$script_url = 'https://hcaptcha.com/1/api.js';
			break;
		case 'turnstile':
			$script_url = 'https://challenges.cloudflare.com/turnstile/v0/api.js'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Cloudflare Turnstile only works from Cloudflare's own script; it loads only when the admin enables the CAPTCHA challenge and selects Turnstile, and the service is documented in the readme (External services).
			break;
	}

	$title        = get_option( 'geogate_block_page_title', 'Access Restricted' );
	$country_code = isset( $context['country_code'] ) ? $context['country_code'] : '';

	?>
	<!DOCTYPE html>
	<html <?php language_attributes(); ?>>
	<head>
		<meta charset="<?php bloginfo( 'charset' ); ?>">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<title><?php echo esc_html( $title ); ?></title>
		<?php
		wp_enqueue_style( 'geogate-captcha', plugin_dir_url( __FILE__ ) . 'assets/css/geogate-captcha.css', array(), '1.0.0' );
		wp_print_styles( 'login' );
		wp_print_styles( 'geogate-captcha' );
		// jQuery comes from the enqueue system, not a hard-coded script tag.
		wp_enqueue_script( 'jquery' );
		wp_print_scripts( 'jquery' );
		if ( ! empty( $script_url ) ) {
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- CAPTCHA provider scripts must load from their external CDN on this standalone page; the service is documented in the readme (External services).
			wp_enqueue_script( 'geogate-captcha-provider', esc_url( $script_url ), array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Third-party CAPTCHA script loaded from the provider; its version is controlled by the provider.
			add_filter( 'script_loader_tag', 'geogate_captcha_provider_script_tag', 10, 3 );
			wp_print_scripts( 'geogate-captcha-provider' );
		}
		?>
	</head>
	<body>
		<div class="geogate-captcha-container">
			<div class="geogate-captcha-icon"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 2.8v5.4c0 4.4-2.9 8.3-7 9.8-4.1-1.5-7-5.4-7-9.8V5.8L12 3z"/><rect x="9.2" y="10.8" width="5.6" height="4.4" rx="1"/><path d="M10.4 10.8V9.5a1.6 1.6 0 0 1 3.2 0v1.3"/></svg></div>
			<h1 class="geogate-captcha-title"><?php echo esc_html( $title ); ?></h1>
			<p class="geogate-captcha-message">
				<?php
				printf(
					/* translators: %s: country code */
					esc_html__( 'Your location (%s) is not currently allowed to access this site. Please complete the verification below to continue.', 'geogate-country-blocker' ),
					esc_html( $country_code )
				);
				?>
			</p>

			<div class="geogate-captcha-error" id="geogate-error"></div>

			<div class="geogate-captcha-widget">
				<?php if ( 'recaptcha_v2' === $provider ) : ?>
					<div class="g-recaptcha" data-sitekey="<?php echo esc_attr( $site_key ); ?>"></div>
				<?php elseif ( 'recaptcha_v3' === $provider ) : ?>
					<input type="hidden" id="geogate-recaptcha-response" name="recaptcha_response">
				<?php elseif ( 'hcaptcha' === $provider ) : ?>
					<div class="h-captcha" data-sitekey="<?php echo esc_attr( $site_key ); ?>"></div>
				<?php elseif ( 'turnstile' === $provider ) : ?>
					<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( $site_key ); ?>"></div>
				<?php endif; ?>
			</div>

			<button type="button" class="geogate-captcha-button" id="geogate-verify-btn">
				<span><?php esc_html_e( 'Verify & Continue', 'geogate-country-blocker' ); ?></span>
			</button>
		</div>

		<?php
		wp_enqueue_script( 'geogate-captcha', plugin_dir_url( __FILE__ ) . 'assets/js/geogate-captcha.js', array( 'jquery' ), '1.0.0', true );
		wp_localize_script(
			'geogate-captcha',
			'geogateCaptcha',
			array(
				'provider' => $provider,
				'siteKey'  => $site_key,
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'geogate_captcha_nonce' ),
				'i18n'     => array(
					'completeCaptcha'    => esc_html__( 'Please complete the CAPTCHA first.', 'geogate-country-blocker' ),
					'verifying'          => esc_html__( 'Verifying...', 'geogate-country-blocker' ),
					'success'            => esc_html__( 'Success!', 'geogate-country-blocker' ),
					'verificationFailed' => esc_html__( 'Verification failed. Please try again.', 'geogate-country-blocker' ),
					'verifyContinue'     => esc_html__( 'Verify & Continue', 'geogate-country-blocker' ),
					'networkError'       => esc_html__( 'Network error. Please try again.', 'geogate-country-blocker' ),
				),
			)
		);
		wp_print_scripts( 'geogate-captcha' );
		?>
	</body>
	</html>
	<?php
	exit;
}


/**
 * ANALYTICS DASHBOARD
 */

/**
 * AJAX handler for getting dashboard stats.
 */
function geogate_get_dashboard_stats() {
	check_ajax_referer( 'geogate_analytics_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Permission denied' ) );
	}

	global $wpdb;
	$table_name = $wpdb->prefix . 'geogate_block_logs';
	$range      = isset( $_POST['range'] ) ? sanitize_text_field( wp_unslash( $_POST['range'] ) ) : '7';

	// Calculate date range based on selection.
	$intervals = array(
		'1'   => DAY_IN_SECONDS,
		'7'   => 7 * DAY_IN_SECONDS,
		'30'  => 30 * DAY_IN_SECONDS,
		'90'  => 90 * DAY_IN_SECONDS,
		'365' => 365 * DAY_IN_SECONDS,
	);

	$interval = isset( $intervals[ $range ] ) ? $intervals[ $range ] : 7 * DAY_IN_SECONDS;

	// Block times are stored in the site's timezone, so the range must
	// be calculated in the site's timezone too (gmdate/UTC shifted every
	// total by the site's UTC offset).
	$an_tz      = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	$an_now     = new DateTimeImmutable( 'now', $an_tz );
	$an_start   = $an_now->modify( '-' . $interval . ' seconds' );
	$start_date = $an_start->format( 'Y-m-d H:i:s' );
	$end_date   = $an_now->format( 'Y-m-d H:i:s' );

	// Get total blocks in range.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$total_blocks = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input; all values in this query go through prepare placeholders.
			"SELECT COUNT(*) FROM $table_name WHERE blocked_time >= %s AND blocked_time <= %s",
			$start_date,
			$end_date
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Get unique IPs blocked.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$unique_ips = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input; all values in this query go through prepare placeholders.
			"SELECT COUNT(DISTINCT ip) FROM $table_name WHERE blocked_time >= %s AND blocked_time <= %s AND ip != '' AND ip != 'unknown'",
			$start_date,
			$end_date
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Get unique countries.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$unique_countries = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input; all values in this query go through prepare placeholders.
			"SELECT COUNT(DISTINCT country_code) FROM $table_name WHERE blocked_time >= %s AND blocked_time <= %s AND country_code != '' AND country_code != 'XX'",
			$start_date,
			$end_date
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Get blocks per day for the chart.
	$group_by    = '1' === $range ? 'HOUR' : 'DAY';
	$date_format = '1' === $range ? '%Y-%m-%d %H:00' : '%Y-%m-%d';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$time_series = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input; all values in this query go through prepare placeholders.
			"SELECT DATE_FORMAT(blocked_time, %s) as period, COUNT(*) as count
			FROM $table_name
			WHERE blocked_time >= %s AND blocked_time <= %s
			GROUP BY period
			ORDER BY period ASC",
			$date_format,
			$start_date,
			$end_date
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Fill every period in the range, including the ones with no
	// blocks: a missing day is a real 0, and the chart must show it as
	// 0 instead of drawing a line straight across the gap.
	$series_counts = array();
	if ( is_array( $time_series ) ) {
		foreach ( $time_series as $series_row ) {
			if ( is_object( $series_row ) ) {
				$series_row = get_object_vars( $series_row );
			}
			$series_counts[ $series_row['period'] ] = (int) $series_row['count'];
		}
	}
	$time_series = array();
	if ( '1' === $range ) {
		$cursor = $an_start->setTime( (int) $an_start->format( 'H' ), 0, 0 );
		$last   = $an_now->setTime( (int) $an_now->format( 'H' ), 0, 0 );
		while ( $cursor <= $last ) {
			$period        = $cursor->format( 'Y-m-d H:00' );
			$time_series[] = array(
				'period' => $period,
				'count'  => isset( $series_counts[ $period ] ) ? $series_counts[ $period ] : 0,
			);
			$cursor        = $cursor->modify( '+1 hour' );
		}
	} else {
		$cursor = $an_start->setTime( 0, 0, 0 );
		$last   = $an_now->setTime( 0, 0, 0 );
		while ( $cursor <= $last ) {
			$period        = $cursor->format( 'Y-m-d' );
			$time_series[] = array(
				'period' => $period,
				'count'  => isset( $series_counts[ $period ] ) ? $series_counts[ $period ] : 0,
			);
			$cursor        = $cursor->modify( '+1 day' );
		}
	}

	// Get top countries.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$top_countries = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input; all values in this query go through prepare placeholders.
			"SELECT country_code, COUNT(*) as count
			FROM $table_name
			WHERE blocked_time >= %s AND blocked_time <= %s AND country_code != '' AND country_code != 'XX'
			GROUP BY country_code
			ORDER BY count DESC, country_code ASC
			LIMIT 10",
			$start_date,
			$end_date
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Get block reasons breakdown.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$block_reasons = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input; all values in this query go through prepare placeholders.
			"SELECT reason, COUNT(*) as count
			FROM $table_name
			WHERE blocked_time >= %s AND blocked_time <= %s
			GROUP BY reason
			ORDER BY count DESC, reason ASC",
			$start_date,
			$end_date
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	// Sanitize block reasons for safe JavaScript output, and return
	// every count as a number. A stored blank reason is shown as what
	// it is, an unknown reason, never as an empty label.
	if ( is_array( $block_reasons ) ) {
		foreach ( $block_reasons as &$reason ) {
			if ( is_object( $reason ) ) {
				$reason = get_object_vars( $reason );
			}
			$reason['reason'] = sanitize_text_field( $reason['reason'] );
			if ( '' === $reason['reason'] ) {
				$reason['reason'] = __( 'Unknown reason', 'geogate-country-blocker' );
			}
			$reason['count'] = (int) $reason['count'];
		}
		unset( $reason );
	}
	if ( is_array( $top_countries ) ) {
		foreach ( $top_countries as &$top_country ) {
			if ( is_object( $top_country ) ) {
				$top_country = get_object_vars( $top_country );
			}
			$top_country['count'] = (int) $top_country['count'];
		}
		unset( $top_country );
	}

	// Get top blocked IPs.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values in these queries always go through $wpdb->prepare placeholders or the $wpdb insert/update helpers; the only interpolated part is the table name, which is $wpdb->prefix plus a fixed plugin string, never user input, and there is no core API or cache for the plugin's own tables.
	$top_ips = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input; all values in this query go through prepare placeholders.
			"SELECT ip,
			(SELECT b2.country_code FROM $table_name b2 WHERE b2.ip = $table_name.ip AND b2.blocked_time >= %s AND b2.blocked_time <= %s ORDER BY b2.blocked_time DESC, b2.id DESC LIMIT 1) as country_code,
			COUNT(*) as count, MAX(blocked_time) as last_seen
			FROM $table_name
			WHERE blocked_time >= %s AND blocked_time <= %s AND ip != '' AND ip != 'unknown'
			GROUP BY ip
			ORDER BY count DESC, ip ASC
			LIMIT 20",
			$start_date,
			$end_date,
			$start_date,
			$end_date
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	if ( is_array( $top_ips ) ) {
		foreach ( $top_ips as &$top_ip ) {
			if ( is_object( $top_ip ) ) {
				$top_ip = get_object_vars( $top_ip );
			}
			$top_ip['count'] = (int) $top_ip['count'];
		}
		unset( $top_ip );
	}

	// Get all-time stats.
	$all_time_total  = $wpdb->get_var( "SELECT COUNT(*) FROM $table_name" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.
	$all_time_unique = $wpdb->get_var( "SELECT COUNT(DISTINCT ip) FROM $table_name WHERE ip != '' AND ip != 'unknown'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix plus a fixed plugin string, never from user input. Custom table for the plugin's own block records, there is no core API for it.

	wp_send_json_success(
		array(
			'total_blocks'     => (int) $total_blocks,
			'unique_ips'       => (int) $unique_ips,
			'unique_countries' => (int) $unique_countries,
			'time_series'      => $time_series,
			'top_countries'    => $top_countries,
			'block_reasons'    => $block_reasons,
			'top_ips'          => $top_ips,
			'all_time_total'   => (int) $all_time_total,
			'all_time_unique'  => (int) $all_time_unique,
		)
	);
}
add_action( 'wp_ajax_geogate_get_dashboard_stats', 'geogate_get_dashboard_stats' );

/**
 * Render the analytics dashboard page.
 */
function geogate_analytics_dashboard_page() {
	// Get available countries for name display.
	$countries = geogate_get_countries();
	?>
	<div class="wrap geogate-analytics-wrap">
		<?php geogate_render_admin_header( 'analytics' ); ?>
		<h1><?php esc_html_e( 'Analytics Dashboard', 'geogate-country-blocker' ); ?></h1>
		<p class="geogate-page-intro"><?php esc_html_e( 'How many visits were blocked, where they came from, and why. Pick a time range to update everything below.', 'geogate-country-blocker' ); ?></p>

		<div class="geogate-analytics-toolbar">
			<span class="geogate-range-label"><?php esc_html_e( 'Show last', 'geogate-country-blocker' ); ?></span>
			<div class="geogate-date-range-selector">
				<button type="button" class="button geogate-range-btn" data-range="1"><?php esc_html_e( '24 Hours', 'geogate-country-blocker' ); ?></button>
				<button type="button" class="button geogate-range-btn active" data-range="7"><?php esc_html_e( '7 Days', 'geogate-country-blocker' ); ?></button>
				<button type="button" class="button geogate-range-btn" data-range="30"><?php esc_html_e( '30 Days', 'geogate-country-blocker' ); ?></button>
				<button type="button" class="button geogate-range-btn" data-range="90"><?php esc_html_e( '90 Days', 'geogate-country-blocker' ); ?></button>
				<button type="button" class="button geogate-range-btn" data-range="365"><?php esc_html_e( '1 Year', 'geogate-country-blocker' ); ?></button>
			</div>
		</div>

		<?php $geogate_retention_days = absint( get_option( 'geogate_log_retention_days', 30 ) ); if ( $geogate_retention_days > 0 ) : ?>
		<p class="description">
			<?php
			/* translators: %d: number of days block logs are kept */
			printf( esc_html__( 'Block logs are kept for the last %d days (Settings, Logging & Alerts), so longer ranges only include the logs that still exist.', 'geogate-country-blocker' ), absint( $geogate_retention_days ) );
			?>
		</p>
		<?php endif; ?>

		<div id="geogate-dashboard-content">
			<div class="geogate-loading">
				<span class="spinner is-active"></span>
				<?php esc_html_e( 'Loading analytics...', 'geogate-country-blocker' ); ?>
			</div>
		</div>
	</div>


	<?php
}


/**
 * ADMIN HELPERS FOR MANAGING THE GEOIP DATABASE
 */
function geogate_geoip_notice_key() {
		$user_id = get_current_user_id();

		return 'geogate_geoip_notice_' . ( $user_id ? $user_id : '0' );
}

function geogate_add_geoip_notice( $message, $type = 'success' ) {
		$allowed_types = array( 'success', 'error', 'warning', 'info' );

	if ( ! in_array( $type, $allowed_types, true ) ) {
			$type = 'success';
	}

		set_transient(
			geogate_geoip_notice_key(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
}

function geogate_geoip_admin_notices() {
	if ( ! current_user_can( 'manage_options' ) ) {
			return;
	}

		$notice = get_transient( geogate_geoip_notice_key() );

	if ( false === $notice ) {
			return;
	}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( $screen && ! in_array( $screen->id, array( 'toplevel_page_geogate_settings', 'geogate_page_geogate_block_logs', 'geogate_page_geogate_analytics' ), true ) ) {
			return;
	}

		delete_transient( geogate_geoip_notice_key() );

		$type  = isset( $notice['type'] ) ? $notice['type'] : 'success';
		$class = 'notice notice-' . sanitize_html_class( $type );

		echo '<div class="' . esc_attr( $class ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
}
add_action( 'admin_notices', 'geogate_geoip_admin_notices' );

function geogate_geoip_redirect_to_settings() {
		$redirect = admin_url( 'admin.php?page=geogate_settings' );
		wp_safe_redirect( $redirect );
		exit;
}

/**
 * Checks that a local file is a real MaxMind DB (.mmdb) database.
 *
 * Nothing is stored until this passes: the file must carry the MaxMind
 * metadata marker, must not contain PHP code, and must parse with the
 * bundled reader. A file that merely starts with the right bytes, or
 * that smuggles code inside, is rejected.
 *
 * @param string $path Path of the temporary file to check.
 * @return true|WP_Error True when the file is a valid database.
 */
function geogate_validate_mmdb_file( $path ) {
	$invalid = new WP_Error( 'geogate_geoip_invalid', __( 'The file is not a valid MaxMind .mmdb database. If you downloaded an archive (.tar.gz or .zip), unpack it first and use the .mmdb file inside.', 'geogate-country-blocker' ) );

	if ( ! is_string( $path ) || '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
		return new WP_Error( 'geogate_geoip_invalid', __( 'The file could not be read.', 'geogate-country-blocker' ) );
	}

	$size = filesize( $path );
	if ( ! $size ) {
		return new WP_Error( 'geogate_geoip_invalid', __( 'The file appears to be empty.', 'geogate-country-blocker' ) );
	}

	$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local temporary file (an upload or a download) to validate it before it is stored.
	if ( false === $content ) {
		return new WP_Error( 'geogate_geoip_invalid', __( 'The file could not be read.', 'geogate-country-blocker' ) );
	}

	// A real database has the metadata marker, and never holds PHP code.
	if ( false === strpos( $content, "\xAB\xCD\xEFMaxMind.com" ) || false !== stripos( $content, '<?php' ) || false !== strpos( $content, '<?=' ) ) {
		return $invalid;
	}
	unset( $content );

	$valid = false;
	try {
		if ( ! class_exists( '\\MaxMind\\Db\\Reader' ) ) {
			require_once plugin_dir_path( __FILE__ ) . 'includes/MaxMind/Db/Reader.php';
			require_once plugin_dir_path( __FILE__ ) . 'includes/MaxMind/Db/Reader/Decoder.php';
			require_once plugin_dir_path( __FILE__ ) . 'includes/MaxMind/Db/Reader/InvalidDatabaseException.php';
			require_once plugin_dir_path( __FILE__ ) . 'includes/MaxMind/Db/Reader/Metadata.php';
			require_once plugin_dir_path( __FILE__ ) . 'includes/MaxMind/Db/Reader/Util.php';
		}
		$reader   = new \MaxMind\Db\Reader( $path );
		$metadata = $reader->metadata();
		$valid    = ! empty( $metadata->databaseType ) && ! empty( $metadata->binaryFormatMajorVersion ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Property names of the bundled MaxMind reader.
		$reader->close();
	} catch ( \Throwable $e ) {
		// The reader can throw a TypeError as well as an Exception
		// (for example, metadata that decodes to a string instead of
		// an array), and either one means the file is not a valid
		// database, so both are rejected here instead of fataling.
		$valid = false;
	}

	return $valid ? true : $invalid;
}

/**
 * Points WordPress' upload folder at the plugin's own uploads folder
 * (uploads/geogate-country-blocker). Added only around the GeoIP
 * upload/sideload call.
 *
 * @param array $dirs Upload directory data from wp_upload_dir().
 * @return array
 */
function geogate_geoip_upload_dir( $dirs ) {
	$subdir         = '/geogate-country-blocker';
	$dirs['subdir'] = $subdir;
	$dirs['path']   = $dirs['basedir'] . $subdir;
	$dirs['url']    = $dirs['baseurl'] . $subdir;
	return $dirs;
}

/**
 * Validates a GeoIP database file and stores it in the plugin's uploads
 * folder with WordPress' own upload handlers.
 *
 * @param array $file      File array (name, tmp_name, size) of an upload or download.
 * @param bool  $sideload  True for a file the plugin downloaded, false for a form upload.
 * @return array|WP_Error  Array with path and filename on success.
 */
function geogate_store_geoip_file( $file, $sideload = false ) {
	if ( ! function_exists( 'wp_handle_upload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	$storage_dir = geogate_get_geoip_storage_dir();
	if ( ! $storage_dir ) {
		wp_delete_file( $file['tmp_name'] );
		return new WP_Error( 'geogate_geoip_storage', __( 'Unable to determine the GeoIP storage directory.', 'geogate-country-blocker' ) );
	}

	$valid = geogate_validate_mmdb_file( $file['tmp_name'] );
	if ( is_wp_error( $valid ) ) {
		wp_delete_file( $file['tmp_name'] );
		return $valid;
	}

	$filename = sanitize_file_name( $file['name'] );
	if ( '' === $filename ) {
		$filename = 'GeoLite2-Country.mmdb';
	}
	if ( 'mmdb' !== strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
		$filename .= '.mmdb';
	}
	$file['name'] = $filename;

	$overrides = array(
		'test_form'                => false,
		'test_type'                => false, // The content was validated above; WordPress cannot sniff .mmdb files.
		'test_upload'              => false,
		'mimes'                    => array( 'mmdb' => 'application/octet-stream' ),
		'unique_filename_callback' => function ( $dir, $name ) {
			return $name; // Keep one database per name: a new upload replaces the old one.
		},
	);

	add_filter( 'upload_dir', 'geogate_geoip_upload_dir' );
	$moved = $sideload ? wp_handle_sideload( $file, $overrides ) : wp_handle_upload( $file, $overrides );
	remove_filter( 'upload_dir', 'geogate_geoip_upload_dir' );

	if ( ! is_array( $moved ) || ! empty( $moved['error'] ) || empty( $moved['file'] ) ) {
		wp_delete_file( $file['tmp_name'] );
		$message = ( is_array( $moved ) && ! empty( $moved['error'] ) ) ? $moved['error'] : __( 'Failed to save the GeoIP database file.', 'geogate-country-blocker' );
		return new WP_Error( 'geogate_geoip_write', $message );
	}

	geogate_protect_geoip_storage_dir( $storage_dir );

	// WordPress may adjust the name while saving, so store the real one.
	$filename = wp_basename( $moved['file'] );
	update_option( 'geogate_geoip_db_path', $filename );

	return array(
		'path'     => $moved['file'],
		'filename' => $filename,
	);
}

function geogate_handle_geoip_download() {
	if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'geogate-country-blocker' ) );
	}

		check_admin_referer( 'geogate_geoip_download' );

		$url = isset( $_POST['geogate_geoip_url'] ) ? esc_url_raw( wp_unslash( $_POST['geogate_geoip_url'] ) ) : '';
		$url = esc_url_raw( trim( $url ) );

	if ( empty( $url ) ) {
			geogate_add_geoip_notice( __( 'Please provide a valid download URL.', 'geogate-country-blocker' ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

		// Validate URL and prevent SSRF attacks - only allow HTTPS from trusted domains.
		$parsed_url = wp_parse_url( $url );

	if ( ! $parsed_url || empty( $parsed_url['host'] ) ) {
			geogate_add_geoip_notice( __( 'Invalid URL provided.', 'geogate-country-blocker' ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

		// Only allow HTTPS URLs (prevent internal network access).
	if ( isset( $parsed_url['scheme'] ) && 'https' !== $parsed_url['scheme'] ) {
			geogate_add_geoip_notice( __( 'Only HTTPS URLs are allowed for security reasons.', 'geogate-country-blocker' ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

		// Block private/reserved IP addresses in the host (prevent SSRF).
		$host = strtolower( $parsed_url['host'] );
	if ( preg_match( '/^(127\.|10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|localhost|::1|fe80::|fc00::)/i', $host ) ) {
			geogate_add_geoip_notice( __( 'Access to internal/private network addresses is not allowed.', 'geogate-country-blocker' ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

		// Additional allowed domains filter.
		$allowed_domains = apply_filters(
			'geogate_allowed_geoip_download_domains',
			array(
				'maxmind.com',
				'github.com',
				'githubusercontent.com',
			)
		);

		$host_domain = $host;
		// Remove 'www.' prefix for comparison.
		$host_domain = preg_replace( '/^www\./', '', $host_domain );

		$is_allowed_domain = false;
	foreach ( $allowed_domains as $allowed_domain ) {
		if ( $host_domain === $allowed_domain || substr( $host_domain, -strlen( '.' . $allowed_domain ) ) === '.' . $allowed_domain ) {
				$is_allowed_domain = true;
				break;
		}
	}

	if ( ! $is_allowed_domain ) {
			geogate_add_geoip_notice( __( 'Downloads are only allowed from trusted GeoIP database sources.', 'geogate-country-blocker' ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

	if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
	}

		// Stop the transfer once it passes the size limit (DoS guard).
		$max_file_size = apply_filters( 'geogate_max_geoip_file_size', 100 * MB_IN_BYTES );
		$limit_size    = function ( $args, $request_url ) use ( $url, $max_file_size ) {
			if ( $request_url === $url ) {
					$args['limit_response_size'] = $max_file_size;
			}
				return $args;
		};
		add_filter( 'http_request_args', $limit_size, 10, 2 );
		$tmp_file = download_url( $url, 60 ); // Uses wp_safe_remote_get(): internal addresses are refused.
		remove_filter( 'http_request_args', $limit_size, 10 );

	if ( is_wp_error( $tmp_file ) ) {
			/* translators: %s: error message */
			geogate_add_geoip_notice( sprintf( __( 'Download failed: %s', 'geogate-country-blocker' ), $tmp_file->get_error_message() ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

		$file_size = filesize( $tmp_file );
	if ( ! $file_size || $file_size > $max_file_size ) {
			wp_delete_file( $tmp_file );
			/* translators: %s: maximum file size */
			geogate_add_geoip_notice( sprintf( __( 'The downloaded file is empty or too large. Maximum size is %s.', 'geogate-country-blocker' ), size_format( $max_file_size ) ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

		$filename = isset( $parsed_url['path'] ) ? basename( $parsed_url['path'] ) : 'GeoLite2-Country.mmdb';
		// Sanitize filename to prevent any path traversal or malicious filenames.
		$filename = sanitize_file_name( $filename );
	if ( empty( $filename ) || '.mmdb' !== strtolower( substr( $filename, -5 ) ) ) {
			$filename = 'GeoLite2-Country.mmdb';
	}

		// The file is validated as a real MaxMind database and stored
		// with wp_handle_sideload() inside the plugin's uploads folder.
		$result = geogate_store_geoip_file(
			array(
				'name'     => $filename,
				'tmp_name' => $tmp_file,
				'size'     => $file_size,
				'error'    => 0,
			),
			true
		);

	if ( is_wp_error( $result ) ) {
			geogate_add_geoip_notice( $result->get_error_message(), 'error' );
	} else {
			/* translators: %s: filename */
			geogate_add_geoip_notice( sprintf( __( 'GeoIP database saved as %s.', 'geogate-country-blocker' ), $result['filename'] ), 'success' );
	}

		geogate_geoip_redirect_to_settings();
}
add_action( 'admin_post_geogate_geoip_download', 'geogate_handle_geoip_download' );

function geogate_handle_geoip_upload() {
	if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'geogate-country-blocker' ) );
	}

		check_admin_referer( 'geogate_geoip_upload' );

	if ( empty( $_FILES['geogate_geoip_file'] ) || ! is_array( $_FILES['geogate_geoip_file'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- An uploaded-file array cannot be run through sanitize functions; its fields are sanitized or validated before use below.
			geogate_add_geoip_notice( __( 'No file was uploaded.', 'geogate-country-blocker' ), 'error' );
			geogate_geoip_redirect_to_settings();
	}

		// The uploaded-file array cannot be run through sanitize
		// functions, so each field is handled on its own: the error code
		// is cast to an integer, the name is sanitized, and the temporary
		// path is never trusted until is_uploaded_file() proves PHP put
		// it there.
		$file = array(
			'name'         => isset( $_FILES['geogate_geoip_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['geogate_geoip_file']['name'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Uploaded-file fields are sanitized one by one; sanitize_file_name is applied to the name here.
				'tmp_name' => isset( $_FILES['geogate_geoip_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['geogate_geoip_file']['tmp_name'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The path is sanitized here and is only used after is_uploaded_file() confirms it is a real upload below.
				'error'    => isset( $_FILES['geogate_geoip_file']['error'] ) ? (int) $_FILES['geogate_geoip_file']['error'] : UPLOAD_ERR_NO_FILE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to an integer; the value is only compared against the UPLOAD_ERR_* constants.
				'size'     => isset( $_FILES['geogate_geoip_file']['size'] ) ? (int) $_FILES['geogate_geoip_file']['size'] : 0, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to an integer; used only for the size limit below.
		);

		if ( UPLOAD_ERR_OK !== $file['error'] ) {
				geogate_add_geoip_notice( __( 'There was an error uploading the file.', 'geogate-country-blocker' ), 'error' );
				geogate_geoip_redirect_to_settings();
		}

		// First prove the file really came from this upload, before
		// anything else reads the temporary path.
		if ( '' === $file['tmp_name'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
				geogate_add_geoip_notice( __( 'The uploaded file could not be validated.', 'geogate-country-blocker' ), 'error' );
				geogate_geoip_redirect_to_settings();
		}

		if ( 'mmdb' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) ) {
				geogate_add_geoip_notice( __( 'Please upload a valid .mmdb database file.', 'geogate-country-blocker' ), 'error' );
				geogate_geoip_redirect_to_settings();
		}

		// Enforce maximum file size limit (100MB) to prevent DoS.
		$max_file_size = apply_filters( 'geogate_max_geoip_file_size', 100 * MB_IN_BYTES );
		$file_size     = filesize( $file['tmp_name'] );
		if ( false === $file_size || $file_size > $max_file_size ) {
				wp_delete_file( $file['tmp_name'] );
				/* translators: %s: maximum file size */
				geogate_add_geoip_notice( sprintf( __( 'The uploaded file is too large. Maximum size is %s.', 'geogate-country-blocker' ), size_format( $max_file_size ) ), 'error' );
				geogate_geoip_redirect_to_settings();
		}

		$result = geogate_store_geoip_file( $file, false );

		if ( is_wp_error( $result ) ) {
				geogate_add_geoip_notice( $result->get_error_message(), 'error' );
		} else {
				/* translators: %s: filename */
				geogate_add_geoip_notice( sprintf( __( 'GeoIP database uploaded as %s.', 'geogate-country-blocker' ), $result['filename'] ), 'success' );
		}

		geogate_geoip_redirect_to_settings();
}
add_action( 'admin_post_geogate_geoip_upload', 'geogate_handle_geoip_upload' );


/**
 * SANITIZE INPUTS
 */
function geogate_sanitize_allowed_countries( $input ) {
	return geogate_normalized_country_list( $input );
}

function geogate_sanitize_blacklisted_ips( $input ) {
	$ips   = is_array( $input ) ? $input : explode( ',', $input );
	$clean = array();
	foreach ( $ips as $ip ) {
		// Canonical form, matching how visitor IPs are written;
		// entries that are not IP addresses can never match a
		// visitor, so they are not kept.
		$canonical = geogate_canonical_ip( (string) $ip );
		if ( '' !== $canonical ) {
			$clean[] = $canonical;
		}
	}
	return array_values( array_unique( $clean ) );
}

function geogate_sanitize_boolean( $input ) {
		return (bool) $input;
}

function geogate_sanitize_mode( $input ) {
		return ( 'block' === $input ) ? 'block' : 'allow';
}

function geogate_sanitize_textarea( $input ) {
		return wp_kses_post( $input );
}

function geogate_sanitize_http_status( $input ) {
		$allowed = array( 403, 410, 451 );
		$input   = (int) $input;
		return in_array( $input, $allowed, true ) ? $input : 403;
}

function geogate_sanitize_url( $input ) {
		return esc_url_raw( trim( $input ) );
}

function geogate_sanitize_redirect_status( $input ) {
		$allowed = array( 301, 302, 307, 308 );
		$input   = (int) $input;
		return in_array( $input, $allowed, true ) ? $input : 302;
}

function geogate_sanitize_positive_int( $input ) {
		return absint( $input );
}

function geogate_sanitize_file_path( $input ) {
	if ( is_array( $input ) ) {
			return '';
	}

		$input = is_string( $input ) ? wp_unslash( $input ) : '';
		$input = trim( $input );

	if ( '' === $input ) {
			return '';
	}

		$normalized = wp_normalize_path( $input );

	if ( function_exists( 'path_is_absolute' ) && path_is_absolute( $normalized ) ) {
			return sanitize_text_field( $normalized );
	}

	if ( preg_match( '#^[a-zA-Z]:/#', $normalized ) ) {
			return sanitize_text_field( $normalized );
	}

		return sanitize_file_name( wp_basename( $normalized ) );
}

function geogate_sanitize_geoip_source( $input ) {
	if ( ! is_string( $input ) ) {
			return 'database';
	}

		$input   = strtolower( trim( $input ) );
		$allowed = array( 'api', 'database' );

		return in_array( $input, $allowed, true ) ? $input : 'database';
}

function geogate_sanitize_captcha_provider( $input ) {
	if ( ! is_string( $input ) ) {
			return 'recaptcha_v2';
	}

		$input   = strtolower( trim( $input ) );
		$allowed = array( 'recaptcha_v2', 'recaptcha_v3', 'hcaptcha', 'turnstile' );

		return in_array( $input, $allowed, true ) ? $input : 'recaptcha_v2';
}

function geogate_sanitize_captcha_threshold( $input ) {
		$threshold = floatval( $input );
	if ( $threshold < 0 ) {
			return 0.1;
	}
	if ( $threshold > 1 ) {
			return 1.0;
	}
		return round( $threshold, 2 );
}

/**
 * Sanitize bypass secret key.
 * Rejects the insecure default 'OpenSesame' and enforces minimum length.
 * Addresses CVE-2026-1675.
 */
function geogate_sanitize_secret_key( $input ) {
		$input = sanitize_text_field( $input );

		// Reject the old insecure default.
	if ( 'OpenSesame' === $input ) {
			add_settings_error(
				'geogate_secret_key',
				'geogate_insecure_key',
				__( 'The secret key "OpenSesame" is a known insecure default and cannot be used. Please choose a unique key.', 'geogate-country-blocker' ),
				'error'
			);
			// Return the existing value to avoid saving the insecure key.
			return get_option( 'geogate_secret_key', '' );
	}

		// Enforce minimum length of 8 characters.
	if ( ! empty( $input ) && strlen( $input ) < 8 ) {
			add_settings_error(
				'geogate_secret_key',
				'geogate_short_key',
				__( 'The secret key must be at least 8 characters long for security.', 'geogate-country-blocker' ),
				'error'
			);
			return get_option( 'geogate_secret_key', '' );
	}

		return $input;
}


/**
 * Sanitize CAPTCHA secret key - keep existing value if masked placeholder is sent.
 */
function geogate_sanitize_captcha_secret_key( $input ) {
		// If the input is the masked placeholder, keep the existing value.
	if ( '••••••••••••••••' === $input || strspn( $input, '••••••••••' ) === strlen( $input ) ) {
			return get_option( 'geogate_captcha_secret_key', '' );
	}
		return sanitize_text_field( $input );
}

function geogate_replace_placeholders( $message, $context = array() ) {
		$placeholders = array(
			'{ip}'           => isset( $context['ip'] ) ? $context['ip'] : '',
			'{country_code}' => isset( $context['country_code'] ) ? $context['country_code'] : '',
			'{reason}'       => isset( $context['reason'] ) ? $context['reason'] : '',
		);

		foreach ( $placeholders as $placeholder => $value ) {
				$message = str_replace( $placeholder, esc_html( $value ), $message );
		}

		return $message;
}
?>
