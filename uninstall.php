<?php
/**
 * Removes GeoGate data when the plugin is deleted from the Plugins screen.
 *
 * @package GeoGate
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes the options, transients, tables, cron event and uploaded
 * GeoIP database of GeoGate for the current site.
 */
function geogate_uninstall_current_site() {
	global $wpdb;

	$options = array(
		'geogate_activity_imported',
		'geogate_activity_schema_version',
		'geogate_alert_email',
		'geogate_allowed_countries',
		'geogate_blacklisted_ips',
		'geogate_block_events_backfilled',
		'geogate_block_events_imported',
		'geogate_block_message',
		'geogate_block_page_title',
		'geogate_block_registration_by_country',
		'geogate_captcha_duration',
		'geogate_captcha_provider',
		'geogate_captcha_secret_key',
		'geogate_captcha_site_key',
		'geogate_captcha_threshold',
		'geogate_enable_captcha',
		'geogate_enable_redirect',
		'geogate_geoip_db_path',
		'geogate_geoip_source',
		'geogate_http_status_code',
		'geogate_live_activity',
		'geogate_log_retention_days',
		'geogate_mode',
		'geogate_redirect_status_code',
		'geogate_redirect_url',
		'geogate_registration_blocked_message',
		'geogate_registration_countries',
		'geogate_registration_mode',
		'geogate_secret_key',
		'geogate_send_email_alerts',
		'geogate_today_visitors',
		'geogate_trusted_ips',
		'geogate_upgrade_300',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	$transients = array(
		'geogate_whitelisted_ips',
		'geogate_captcha_verified_ips',
		'geogate_activity_cleanup',
		'geogate_block_events_cleanup',
	);
	foreach ( $transients as $transient ) {
		delete_transient( $transient );
	}

	// Cached country lookups use a hashed key, so match them by prefix.
	$like = $wpdb->esc_like( '_transient_geogate_country' ) . '%';
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $like, $wpdb->esc_like( '_transient_timeout_geogate_country' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of the plugin's own cached lookups on uninstall.

	$tables = array( 'geogate_activity_visitors', 'geogate_daily_visitors', 'geogate_request_buckets', 'geogate_block_events', 'geogate_block_logs' );
	foreach ( $tables as $table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . $table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Dropping the plugin's own tables on uninstall; names are built from the table prefix and fixed strings.
	}

	wp_clear_scheduled_hook( 'geogate_cleanup_logs_event' );

	// Remove the GeoIP databases stored in uploads/geogate-country-blocker.
	$uploads = wp_upload_dir();
	if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$dir = trailingslashit( $uploads['basedir'] ) . 'geogate-country-blocker';
			if ( $wp_filesystem->is_dir( $dir ) ) {
				$wp_filesystem->delete( $dir, true );
			}
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $geogate_site_id ) {
		switch_to_blog( $geogate_site_id );
		geogate_uninstall_current_site();
		restore_current_blog();
	}
} else {
	geogate_uninstall_current_site();
}
