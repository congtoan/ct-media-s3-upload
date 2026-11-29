<?php
/**
 * Bucket list: storage (network-wide option), legacy import, validation,
 * S3 clients and connection test.
 *
 * Stored bucket record:
 *   id, label, endpoint, region, bucket, access_key, secret (encrypted), acl,
 *   path_style (bool), prefix, enabled (bool), delete_objects (bool),
 *   sites ('all' or int[] of blog IDs), created, updated, source ('dashboard'|'legacy')
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aws\S3\S3Client;

class CT_Media_S3_Buckets {
	const OPTION        = 'ct_media_s3_buckets';
	const STATUS_OPTION = 'ct_media_s3_status';
	const ACLS          = [ 'public-read', 'private', '' ]; // '' = bucket default (no ACL header)

	/** @var S3Client[] */
	private static $clients = [];

	/* ---------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------- */

	/** @return array<string,array> keyed by id */
	public static function all() {
		$list = get_site_option( self::OPTION, [] );
		return is_array( $list ) ? $list : [];
	}

	public static function get( $id ) {
		$list = self::all();
		return isset( $list[ $id ] ) ? $list[ $id ] : null;
	}

	public static function save_all( array $list ) {
		update_site_option( self::OPTION, $list );
		self::$clients = [];
	}

	public static function put( array $bucket ) {
		$list                  = self::all();
		$list[ $bucket['id'] ] = $bucket;
		self::save_all( $list );
	}

	public static function delete( $id ) {
		$list = self::all();
		unset( $list[ $id ] );
		self::save_all( $list );
		$status = self::all_status();
		unset( $status[ $id ] );
		update_site_option( self::STATUS_OPTION, $status );
	}

	public static function new_id() {
		return 'b' . strtolower( wp_generate_password( 10, false, false ) );
	}

	/**
	 * Enabled buckets that apply to the given blog.
	 *
	 * @return array<string,array>
	 */
	public static function active_for_blog( $blog_id = null ) {
		$blog_id = $blog_id ? (int) $blog_id : get_current_blog_id();
		$out     = [];
		foreach ( self::all() as $id => $b ) {
			if ( empty( $b['enabled'] ) ) {
				continue;
			}
			if ( $b['sites'] !== 'all' && ! in_array( $blog_id, array_map( 'intval', (array) $b['sites'] ), true ) ) {
				continue;
			}
			$out[ $id ] = $b;
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Status (last upload/delete result per bucket)
	 * ------------------------------------------------------------------- */

	public static function all_status() {
		$s = get_site_option( self::STATUS_OPTION, [] );
		return is_array( $s ) ? $s : [];
	}

	/**
	 * @param array $results [ bucket_id => [ 'ok' => int, 'fail' => int, 'error' => string ] ]
	 */
	public static function record_status( array $results ) {
		if ( ! $results ) {
			return;
		}
		$status = self::all_status();
		$now    = time();
		foreach ( $results as $id => $r ) {
			$s = isset( $status[ $id ] ) ? $status[ $id ] : [];
			if ( $r['ok'] > 0 ) {
				$s['last_ok'] = $now;
			}
			if ( $r['fail'] > 0 ) {
				$s['last_error']     = $now;
				$s['last_error_msg'] = mb_substr( (string) $r['error'], 0, 300 );
			}
			$status[ $id ] = $s;
		}
		update_site_option( self::STATUS_OPTION, $status );
	}

	/* ---------------------------------------------------------------------
	 * Legacy (1.x) import
	 * ------------------------------------------------------------------- */

	/**
	 * Runs on every load; does work only once (when the option does not exist yet).
	 * Imports the bucket configured with CT_MEDIA_S3_* constants or config-s3.php.
	 */
	public static function maybe_import_legacy() {
		if ( get_site_option( self::OPTION, null ) !== null ) {
			return;
		}
		$list   = [];
		$legacy = self::read_legacy_config();
		if ( $legacy ) {
			$now            = time();
			$list['legacy'] = [
				'id'             => 'legacy',
				'label'          => $legacy['BUCKET'] . ' (' . $legacy['REGION'] . ')',
				'endpoint'       => self::normalize_endpoint( $legacy['ENDPOINT'] ),
				'region'         => $legacy['REGION'],
				'bucket'         => $legacy['BUCKET'],
				'access_key'     => $legacy['ACCESS_KEY'],
				'secret'         => CT_Media_S3_Crypto::encrypt( $legacy['SECRET_KEY'] ),
				'acl'            => $legacy['ACL'],
				'path_style'     => $legacy['PATH_STYLE'],
				'prefix'         => '',
				'enabled'        => true,
				'delete_objects' => true,
				'sites'          => 'all',
				'created'        => $now,
				'updated'        => $now,
				'source'         => 'legacy',
			];
		}
		// add_site_option() does nothing if another request created the option first.
		add_site_option( self::OPTION, $list );
		if ( $legacy ) {
			error_log( 'CT Media S3: imported legacy bucket ' . $legacy['BUCKET'] . ' into the bucket list' );
		}
	}

	/** @return array|null */
	public static function read_legacy_config() {
		$legacy_file = CT_MEDIA_S3_DIR . '/config-s3.php';
		if ( ! defined( 'CT_MEDIA_S3_ACCESS_KEY' ) && file_exists( $legacy_file ) ) {
			require_once $legacy_file;
		}
		$settings = [];
		foreach ( [ 'ENDPOINT', 'REGION', 'ACCESS_KEY', 'SECRET_KEY', 'BUCKET' ] as $k ) {
			if ( defined( "CT_MEDIA_S3_{$k}" ) ) {
				$settings[ $k ] = (string) constant( "CT_MEDIA_S3_{$k}" );
			} elseif ( defined( "S3_{$k}" ) ) {
				$settings[ $k ] = (string) constant( "S3_{$k}" );
			} else {
				return null;
			}
		}
		$settings['ACL']        = defined( 'CT_MEDIA_S3_ACL' ) ? (string) CT_MEDIA_S3_ACL : 'public-read';
		$settings['PATH_STYLE'] = defined( 'CT_MEDIA_S3_PATH_STYLE' ) ? (bool) CT_MEDIA_S3_PATH_STYLE : true;
		return $settings;
	}

	/* ---------------------------------------------------------------------
	 * Validation
	 * ------------------------------------------------------------------- */

	public static function normalize_endpoint( $endpoint ) {
		$endpoint = trim( (string) $endpoint );
		if ( $endpoint !== '' && ! preg_match( '#^https?://#i', $endpoint ) ) {
			$endpoint = 'https://' . $endpoint;
		}
		return untrailingslashit( $endpoint );
	}

	public static function normalize_prefix( $prefix ) {
		$prefix = str_replace( '\\', '/', trim( (string) $prefix ) );
		$prefix = preg_replace( '#/+#', '/', $prefix );
		return trim( $prefix, '/' );
	}

	/**
	 * Build a bucket record from submitted form data.
	 *
	 * @param array      $in       raw input (unslashed)
	 * @param array|null $existing record being edited (secret kept when left empty)
	 * @return array|WP_Error record with 'secret_plain' (not stored) or error
	 */
	public static function from_input( array $in, $existing = null ) {
		$get = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
		};

		$b = [
			'id'             => $existing ? $existing['id'] : self::new_id(),
			'label'          => sanitize_text_field( $get( 'label' ) ),
			'endpoint'       => self::normalize_endpoint( $get( 'endpoint' ) ),
			'region'         => sanitize_text_field( $get( 'region' ) ),
			'bucket'         => $get( 'bucket' ),
			'access_key'     => $get( 'access_key' ),
			'acl'            => $get( 'acl' ),
			'path_style'     => ! empty( $in['path_style'] ),
			'prefix'         => self::normalize_prefix( $get( 'prefix' ) ),
			'enabled'        => $existing ? ! empty( $existing['enabled'] ) : true,
			'delete_objects' => ! empty( $in['delete_objects'] ),
			'sites'          => 'all',
			'created'        => $existing ? $existing['created'] : time(),
			'updated'        => time(),
			'source'         => $existing ? $existing['source'] : 'dashboard',
		];

		$secret = $get( 'secret' );
		if ( $secret === '' && $existing ) {
			$secret = CT_Media_S3_Crypto::decrypt( $existing['secret'] );
			if ( $secret === false ) {
				return new WP_Error( 'secret', __( 'The stored secret key cannot be decrypted (the WordPress salts may have changed). Enter the secret key again.', 'ct-media-s3-upload' ) );
			}
		}
		$b['secret_plain'] = $secret;

		if ( is_multisite() && isset( $in['sites_mode'] ) && $in['sites_mode'] === 'selected' ) {
			$ids        = isset( $in['sites'] ) ? array_values( array_unique( array_filter( array_map( 'intval', (array) $in['sites'] ) ) ) ) : [];
			$b['sites'] = $ids;
		}

		$errors = [];
		if ( ! filter_var( $b['endpoint'], FILTER_VALIDATE_URL ) ) {
			$errors[] = __( 'Endpoint must be a URL, e.g. https://us-ord-1.linodeobjects.com', 'ct-media-s3-upload' );
		}
		if ( $b['region'] === '' ) {
			$errors[] = __( 'Region is required (e.g. us-ord-1, us-east-1, auto).', 'ct-media-s3-upload' );
		}
		if ( ! preg_match( '/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $b['bucket'] ) ) {
			$errors[] = __( 'Bucket name is invalid (3-63 characters: lowercase letters, digits, dots, hyphens).', 'ct-media-s3-upload' );
		}
		if ( $b['access_key'] === '' || $b['secret_plain'] === '' ) {
			$errors[] = __( 'Access key and secret key are required.', 'ct-media-s3-upload' );
		}
		if ( ! in_array( $b['acl'], self::ACLS, true ) ) {
			$errors[] = __( 'Invalid ACL.', 'ct-media-s3-upload' );
		}
		if ( $b['prefix'] !== '' && ! preg_match( '#^[A-Za-z0-9._\-/]+$#', $b['prefix'] ) ) {
			$errors[] = __( 'Prefix may only contain letters, digits, dots, hyphens, underscores and slashes.', 'ct-media-s3-upload' );
		}
		if ( is_array( $b['sites'] ) && ! $b['sites'] ) {
			$errors[] = __( 'Select at least one site, or choose "All sites".', 'ct-media-s3-upload' );
		}
		if ( $b['label'] === '' ) {
			$b['label'] = $b['bucket'] . ' (' . $b['region'] . ')';
		}

		// Same endpoint + bucket + prefix already in the list?
		foreach ( self::all() as $other ) {
			if ( $other['id'] === $b['id'] ) {
				continue;
			}
			if ( self::same_target( $other, $b ) && $other['prefix'] === $b['prefix'] ) {
				/* translators: %s: label of the existing bucket */
				$errors[] = sprintf( __( 'This bucket (same endpoint, bucket and prefix) is already in the list: %s', 'ct-media-s3-upload' ), $other['label'] );
				break;
			}
		}

		if ( $errors ) {
			return new WP_Error( 'invalid', implode( "\n", $errors ) );
		}
		return $b;
	}

	public static function same_target( array $a, array $b ) {
		$host = function ( $e ) {
			return strtolower( (string) wp_parse_url( self::normalize_endpoint( $e ), PHP_URL_HOST ) );
		};
		return $host( $a['endpoint'] ) === $host( $b['endpoint'] ) && $a['bucket'] === $b['bucket'];
	}

	/** Remove the transient plain secret and encrypt it for storage. */
	public static function prepare_for_storage( array $b ) {
		$b['secret'] = CT_Media_S3_Crypto::encrypt( $b['secret_plain'] );
		unset( $b['secret_plain'] );
		return $b;
	}

	/* ---------------------------------------------------------------------
	 * S3 client
	 * ------------------------------------------------------------------- */

	/**
	 * @param array $b bucket record (stored: encrypted 'secret'; or form: 'secret_plain')
	 * @return S3Client|WP_Error
	 */
	public static function client( array $b ) {
		$cache_key = isset( $b['secret_plain'] ) ? null : $b['id'] . '|' . $b['updated'];
		if ( $cache_key && isset( self::$clients[ $cache_key ] ) ) {
			return self::$clients[ $cache_key ];
		}
		$secret = isset( $b['secret_plain'] ) ? $b['secret_plain'] : CT_Media_S3_Crypto::decrypt( $b['secret'] );
		if ( $secret === false || $secret === '' ) {
			return new WP_Error( 'secret', 'secret key cannot be decrypted (WordPress salts changed?) - re-enter it in the dashboard' );
		}
		$client = new S3Client( [
			'version'                 => 'latest',
			'region'                  => $b['region'],
			'endpoint'                => $b['endpoint'],
			'use_path_style_endpoint' => (bool) $b['path_style'],
			'credentials'             => [
				'key'    => $b['access_key'],
				'secret' => $secret,
			],
			'http'                    => [
				'connect_timeout' => 10,
				'timeout'         => 120,
			],
			'retries'                 => 2,
		] );
		if ( $cache_key ) {
			self::$clients[ $cache_key ] = $client;
		}
		return $client;
	}

	/** Object key for a path relative to the uploads base dir. */
	public static function object_key( array $b, $relative ) {
		$relative = ltrim( str_replace( '\\', '/', (string) $relative ), '/' );
		return $b['prefix'] !== '' ? $b['prefix'] . '/' . $relative : $relative;
	}

	/* ---------------------------------------------------------------------
	 * Connection test
	 * ------------------------------------------------------------------- */

	/**
	 * Checks: bucket reachable (HeadBucket), write (PutObject with the chosen ACL),
	 * delete (DeleteObject). Delete failure is fatal only when "delete objects" is on.
	 *
	 * @return array{ok:bool, steps:array, warnings:string[]}
	 */
	public static function test( array $b ) {
		$steps    = [];
		$warnings = [];
		$client   = self::client( $b );
		if ( is_wp_error( $client ) ) {
			return [ 'ok' => false, 'steps' => [ [ 'step' => 'client', 'ok' => false, 'msg' => $client->get_error_message() ] ], 'warnings' => [] ];
		}

		try {
			$client->headBucket( [ 'Bucket' => $b['bucket'] ] );
			$steps[] = [ 'step' => 'head', 'ok' => true, 'msg' => __( 'Bucket reachable, credentials accepted', 'ct-media-s3-upload' ) ];
		} catch ( \Throwable $e ) {
			$steps[] = [ 'step' => 'head', 'ok' => false, 'msg' => self::error_text( $e ) ];
			return [ 'ok' => false, 'steps' => $steps, 'warnings' => $warnings ];
		}

		$key  = self::object_key( $b, '.ct-media-s3-test/' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 8, false, false ) . '.txt' );
		$args = [
			'Bucket'      => $b['bucket'],
			'Key'         => $key,
			'Body'        => 'CT Media S3 Upload connection test - safe to delete.',
			'ContentType' => 'text/plain',
		];
		if ( $b['acl'] !== '' ) {
			$args['ACL'] = $b['acl'];
		}
		try {
			$client->putObject( $args );
			/* translators: %s: object key */
			$steps[] = [ 'step' => 'put', 'ok' => true, 'msg' => sprintf( __( 'Test file written: %s', 'ct-media-s3-upload' ), $key ) ];
		} catch ( \Throwable $e ) {
			$steps[] = [ 'step' => 'put', 'ok' => false, 'msg' => self::error_text( $e ) ];
			return [ 'ok' => false, 'steps' => $steps, 'warnings' => $warnings ];
		}

		try {
			$client->deleteObject( [ 'Bucket' => $b['bucket'], 'Key' => $key ] );
			$steps[] = [ 'step' => 'delete', 'ok' => true, 'msg' => __( 'Test file deleted', 'ct-media-s3-upload' ) ];
		} catch ( \Throwable $e ) {
			$fatal   = ! empty( $b['delete_objects'] );
			$steps[] = [ 'step' => 'delete', 'ok' => ! $fatal, 'msg' => self::error_text( $e ) ];
			if ( $fatal ) {
				return [ 'ok' => false, 'steps' => $steps, 'warnings' => $warnings ];
			}
			/* translators: %s: object key */
			$warnings[] = sprintf( __( 'Could not delete the test file %s. Delete it manually.', 'ct-media-s3-upload' ), $key );
		}

		$mc = self::media_cloud_target();
		if ( $mc && self::same_target( $mc, $b ) ) {
			$warnings[] = __( 'This is the same bucket Media Cloud already uploads to. Files would be uploaded twice.', 'ct-media-s3-upload' );
		}

		return [ 'ok' => true, 'steps' => $steps, 'warnings' => $warnings ];
	}

	/** Media Cloud's bucket on the main site, if configured (for the duplicate warning). */
	public static function media_cloud_target() {
		$get = function ( $name ) {
			return is_multisite() ? get_blog_option( get_main_site_id(), $name ) : get_option( $name );
		};
		$endpoint = $get( 'mcloud-storage-s3-endpoint' );
		$bucket   = $get( 'mcloud-storage-s3-bucket' );
		if ( ! $endpoint || ! $bucket ) {
			return null;
		}
		return [ 'endpoint' => $endpoint, 'bucket' => $bucket ];
	}

	public static function error_text( \Throwable $e ) {
		if ( $e instanceof \Aws\Exception\AwsException ) {
			$code = $e->getAwsErrorCode();
			$msg  = $e->getAwsErrorMessage();
			$http = $e->getStatusCode();
			if ( $code || $msg ) {
				$text = trim( ( $code && $code !== (string) $http ? "{$code}: " : '' ) . ( $msg ? $msg : '' ) );
				if ( $http && strpos( $text, (string) $http ) === false ) {
					$text = "HTTP {$http} " . $text;
				}
				if ( $http === 403 ) {
					$text .= ' - ' . __( 'access denied: check the access key, secret key and the key permissions for this bucket', 'ct-media-s3-upload' );
				} elseif ( $http === 404 ) {
					$text .= ' - ' . __( 'bucket not found: check the bucket name, endpoint and region', 'ct-media-s3-upload' );
				}
				return $text;
			}
			$prev = $e->getPrevious();
			if ( $prev ) {
				return $prev->getMessage();
			}
		}
		return $e->getMessage();
	}
}
