<?php
/**
 * Local GeoIP lookup helper.
 */

if ( ! defined( 'ABSPATH' ) ) {
		exit;
}

use MaxMind\Db\Reader;
use MaxMind\Db\Reader\InvalidDatabaseException;

if ( ! function_exists( 'geogate_get_country_code_for_ip' ) ) {
		/**
		 * Returns the ISO country code for an IP address using the configured lookup method.
		 *
		 * Local Database mode is the default and never sends the visitor IP
		 * anywhere: when the database has no answer, the country is unknown
		 * rather than falling back to the remote API. The remote API runs
		 * only when the administrator has explicitly selected it.
		 *
		 * @param string $ip The IP address.
		 *
		 * @return string|null The ISO country code or null if not available.
		 */
	function geogate_get_country_code_for_ip( $ip ) {
		if ( empty( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return null;
		}

			$method = geogate_get_geoip_lookup_method();

		if ( 'database' === $method ) {
				$code = geogate_geoip_lookup_via_database( $ip );

				return ! empty( $code ) ? strtoupper( $code ) : null;
		}

		if ( 'api' === $method ) {
				$code = geogate_geoip_lookup_via_api( $ip );

			if ( ! empty( $code ) ) {
					return strtoupper( $code );
			}

				// The local database is on the site's own server, so
				// falling back to it sends nothing out.
				$fallback = geogate_geoip_lookup_via_database( $ip );

				return ! empty( $fallback ) ? strtoupper( $fallback ) : null;
		}

			// Defensive: an unexpected method value never phones home either.
			$code = geogate_geoip_lookup_via_database( $ip );

			return ! empty( $code ) ? strtoupper( $code ) : null;
	}
}

if ( ! function_exists( 'geogate_geoip_lookup_via_api' ) ) {
		/**
		 * Looks up the country code for an IP address using the remote API.
		 *
		 * @param string $ip The IP address.
		 *
		 * @return string|null The ISO country code or null if unavailable.
		 */
	function geogate_geoip_lookup_via_api( $ip ) {
		if ( empty( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return null;
		}

			$default_url = 'http://ip-api.com/json/' . rawurlencode( $ip );
			$api_url     = apply_filters( 'geogate_geoip_api_url', $default_url, $ip );

		if ( empty( $api_url ) ) {
				return null;
		}

			$response = wp_remote_get( $api_url, array( 'timeout' => 5 ) );

		if ( is_wp_error( $response ) ) {
				return null;
		}

			$body = wp_remote_retrieve_body( $response );

		if ( empty( $body ) ) {
				return null;
		}

			$data = json_decode( $body );

		if ( ! $data || ! is_object( $data ) ) {
				return null;
		}

			$code = null;

		if ( isset( $data->countryCode ) && is_string( $data->countryCode ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Property of the ip-api.com JSON response.
				$code = $data->countryCode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Property of the ip-api.com JSON response.
		}

			/**
			 * Filters the country code returned from the remote API lookup.
			 *
			 * @param string|null $code The country code returned by the API.
			 * @param object      $data The decoded API response body.
			 * @param string      $ip   The IP address that was looked up.
			 */
			$code = apply_filters( 'geogate_geoip_api_country_code', $code, $data, $ip );

			return $code ? strtoupper( $code ) : null;
	}
}

if ( ! function_exists( 'geogate_geoip_lookup_via_database' ) ) {
		/**
		 * Looks up the country code for an IP address using local MaxMind resources.
		 *
		 * @param string $ip The IP address.
		 *
		 * @return string|null The ISO country code or null if unavailable.
		 */
	function geogate_geoip_lookup_via_database( $ip ) {
		if ( empty( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return null;
		}

			$db_path = geogate_get_geoip_database_path();

			// Prefer the legacy PHP GeoIP extension if it exists.
		if ( function_exists( 'geoip_country_code_by_name' ) ) {
				$code = @geoip_country_code_by_name( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( ! empty( $code ) ) {
					return strtoupper( $code );
			}
		}

			// Try the PECL maxminddb extension if it is present.
		if ( $db_path && function_exists( 'maxminddb_open' ) && function_exists( 'maxminddb_lookup_string' ) && function_exists( 'maxminddb_close' ) ) {
				$reader = @maxminddb_open( $db_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( is_resource( $reader ) ) {
					$lookup = maxminddb_lookup_string( $reader, $ip );

				if ( is_array( $lookup ) && isset( $lookup['record'] ) && is_array( $lookup['record'] ) ) {
					$record = $lookup['record'];

					if ( isset( $record['country']['iso_code'] ) ) {
								maxminddb_close( $reader );
								return strtoupper( $record['country']['iso_code'] );
					}

					if ( isset( $record['registered_country']['iso_code'] ) ) {
									maxminddb_close( $reader );
									return strtoupper( $record['registered_country']['iso_code'] );
					}

					if ( isset( $record['traits']['iso_code'] ) ) {
						maxminddb_close( $reader );
						return strtoupper( $record['traits']['iso_code'] );
					}
				}

						maxminddb_close( $reader );
			}
		}

			static $reader        = null;
			static $reader_failed = false;
			static $reader_path   = null;

		if ( $reader_failed ) {
				return null;
		}

		if ( empty( $db_path ) || ! file_exists( $db_path ) || ! is_readable( $db_path ) ) {
			if ( $reader && method_exists( $reader, 'close' ) ) {
					$reader->close();
			}
				$reader        = null;
				$reader_path   = null;
				$reader_failed = false;
				return null;
		}

		if ( null !== $reader_path && $reader_path !== $db_path && $reader && method_exists( $reader, 'close' ) ) {
				$reader->close();
				$reader        = null;
				$reader_failed = false;
		}

		if ( null === $reader ) {
			if ( ! class_exists( '\\MaxMind\\Db\\Reader' ) ) {
					require_once plugin_dir_path( __FILE__ ) . 'MaxMind/Db/Reader.php';
					require_once plugin_dir_path( __FILE__ ) . 'MaxMind/Db/Reader/Decoder.php';
					require_once plugin_dir_path( __FILE__ ) . 'MaxMind/Db/Reader/InvalidDatabaseException.php';
					require_once plugin_dir_path( __FILE__ ) . 'MaxMind/Db/Reader/Metadata.php';
					require_once plugin_dir_path( __FILE__ ) . 'MaxMind/Db/Reader/Util.php';
			}

			try {
					$reader      = new Reader( $db_path );
					$reader_path = $db_path;
			} catch ( InvalidDatabaseException $e ) {
					$reader_failed = true;

				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						error_log( 'GeoGate: Invalid MaxMind database - ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Runs only when WP_DEBUG is on, so a broken GeoIP database is diagnosable; nothing is logged in normal operation.
				}

					return null;
			} catch ( \InvalidArgumentException $e ) {
					$reader_failed = true;

				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						error_log( 'GeoGate: Unable to open MaxMind database - ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Runs only when WP_DEBUG is on, so a broken GeoIP database is diagnosable; nothing is logged in normal operation.
				}

					return null;
			}
		}

		if ( ! $reader ) {
				return null;
		}

		try {
				$record = $reader->get( $ip );
		} catch ( \Exception $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'GeoGate: GeoIP lookup failed - ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Runs only when WP_DEBUG is on, so a broken GeoIP database is diagnosable; nothing is logged in normal operation.
			}

				return null;
		}

		if ( isset( $record['country']['iso_code'] ) ) {
				return strtoupper( $record['country']['iso_code'] );
		}

		if ( isset( $record['registered_country']['iso_code'] ) ) {
				return strtoupper( $record['registered_country']['iso_code'] );
		}

		if ( isset( $record['traits']['iso_code'] ) ) {
				return strtoupper( $record['traits']['iso_code'] );
		}

			return null;
	}
}

if ( ! function_exists( 'geogate_get_geoip_storage_dir' ) ) {
		/**
		 * Returns the directory path used to store GeoIP databases managed by the plugin.
		 *
		 * @return string Empty string if the uploads directory could not be determined.
		 */
	function geogate_get_geoip_storage_dir() {
			$uploads = wp_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
				return '';
		}

			$base_dir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';

		if ( empty( $base_dir ) ) {
				return '';
		}

			return trailingslashit( wp_normalize_path( $base_dir ) ) . 'geogate-country-blocker';
	}
}

if ( ! function_exists( 'geogate_protect_geoip_storage_dir' ) ) {
		/**
		 * Blocks direct web access to the GeoIP storage folder. The
		 * databases are read from the filesystem by the plugin only, so
		 * nothing in the folder needs to be reachable over HTTP. An
		 * index.html stops directory listings, and the .htaccess rule
		 * denies direct requests on Apache.
		 *
		 * @param string $storage_dir The storage folder to protect.
		 */
	function geogate_protect_geoip_storage_dir( $storage_dir ) {
		if ( ! is_string( $storage_dir ) || '' === $storage_dir || ! is_dir( $storage_dir ) ) {
				return;
		}

			// Write the protection files with WP_Filesystem. The
			// databases are non-executable .mmdb files, so if the
			// filesystem needs credentials these files are skipped.
			global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( empty( $wp_filesystem ) ) {
				WP_Filesystem();
		}
		if ( empty( $wp_filesystem ) ) {
				return;
		}

			$index_file = trailingslashit( $storage_dir ) . 'index.html';
		if ( ! $wp_filesystem->exists( $index_file ) ) {
				$wp_filesystem->put_contents( $index_file, '', FS_CHMOD_FILE );
		}

			$htaccess_file = trailingslashit( $storage_dir ) . '.htaccess';
		if ( ! $wp_filesystem->exists( $htaccess_file ) ) {
				$wp_filesystem->put_contents( $htaccess_file, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n", FS_CHMOD_FILE );
		}
	}
}

if ( ! function_exists( 'geogate_get_geoip_database_path' ) ) {
		/**
		 * Retrieves the configured path to the MaxMind GeoIP database.
		 *
		 * @return string|null
		 */
	function geogate_get_geoip_database_path() {
			$db_path = get_option( 'geogate_geoip_db_path', '' );
			$db_path = apply_filters( 'geogate_geoip_database_path', $db_path );

			$db_path = is_string( $db_path ) ? trim( $db_path ) : '';

		if ( '' === $db_path ) {
				$storage_dir = geogate_get_geoip_storage_dir();

			if ( $storage_dir && is_dir( $storage_dir ) ) {
				$files = glob( trailingslashit( $storage_dir ) . '*.mmdb' );

				if ( ! empty( $files ) ) {
						$first_file = reset( $files );

					if ( $first_file ) {
						update_option( 'geogate_geoip_db_path', basename( $first_file ) );

						return $first_file;
					}
				}
			}

				return null;
		}

			$normalized_path = wp_normalize_path( $db_path );

		if ( function_exists( 'path_is_absolute' ) && path_is_absolute( $normalized_path ) ) {
				return $normalized_path;
		}

		if ( preg_match( '#^[a-zA-Z]:/#', $normalized_path ) ) { // Windows absolute paths may not be caught above.
				return $normalized_path;
		}

			$storage_dir = geogate_get_geoip_storage_dir();

		if ( ! $storage_dir ) {
				return $normalized_path;
		}

			return trailingslashit( $storage_dir ) . basename( $normalized_path );
	}
}

if ( ! function_exists( 'geogate_get_geoip_lookup_method' ) ) {
		/**
		 * Retrieves the selected GeoIP lookup method.
		 *
		 * @return string Either 'api' or 'database'.
		 */
	function geogate_get_geoip_lookup_method() {
			// Local Database is the default: no visitor data leaves the
			// server unless the administrator explicitly selects the
			// remote API in Settings.
			$method = get_option( 'geogate_geoip_source', 'database' );
			$method = apply_filters( 'geogate_geoip_lookup_method', $method );

		if ( ! is_string( $method ) ) {
				return 'database';
		}

			$method = strtolower( trim( $method ) );

			return in_array( $method, array( 'api', 'database' ), true ) ? $method : 'database';
	}
}
