<?php
/**
 * Mirrors attachment files to every active bucket, and deletes them there.
 *
 * Hook order matters when Media Cloud is active: this runs on
 * wp_update_attachment_metadata priority 20, before Media Cloud (priority 1000)
 * which may delete the local files after offloading them.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use GuzzleHttp\Promise\Utils as PromiseUtils;

class CT_Media_S3_Sync {
	/** Requests sent in parallel (all buckets x all files of one attachment). */
	const CONCURRENCY = 8;

	/** @var array<int,string[]> relative paths collected before an attachment is deleted */
	private $files_to_delete = [];

	public function __construct() {
		add_filter( 'wp_update_attachment_metadata', [ $this, 'upload' ], 20, 2 );
		add_action( 'before_delete_post', [ $this, 'collect_before_delete' ], 10 );
		add_action( 'delete_attachment', [ $this, 'delete' ], 20 );
	}

	/* ---------------------------------------------------------------------
	 * Upload
	 * ------------------------------------------------------------------- */

	public function upload( $metadata, $attachment_id ) {
		$buckets = CT_Media_S3_Buckets::active_for_blog();
		if ( ! $buckets ) {
			return $metadata;
		}

		$base_dir = wp_upload_dir()['basedir'];
		$file     = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return $metadata;
		}

		// Local files: original + every generated size.
		$files = [];
		if ( file_exists( $file ) ) {
			$files[] = $file;
		}
		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$size_file = path_join( dirname( $file ), $size['file'] );
				if ( file_exists( $size_file ) ) {
					$files[] = $size_file;
				}
			}
		}
		$files = array_values( array_unique( $files ) );
		if ( ! $files ) {
			return $metadata;
		}

		$jobs = [];
		foreach ( $buckets as $id => $b ) {
			foreach ( $files as $f ) {
				$jobs[] = [ 'bucket' => $id, 'file' => $f, 'key' => CT_Media_S3_Buckets::object_key( $b, self::relative( $f, $base_dir ) ) ];
			}
		}

		$this->run( $buckets, $jobs, 'upload' );
		return $metadata;
	}

	/* ---------------------------------------------------------------------
	 * Delete
	 * ------------------------------------------------------------------- */

	/** Remember the relative paths while the metadata still exists. */
	public function collect_before_delete( $post_id ) {
		if ( get_post_type( $post_id ) !== 'attachment' ) {
			return;
		}
		$base_dir = wp_upload_dir()['basedir'];
		$file     = get_attached_file( $post_id );
		$metadata = wp_get_attachment_metadata( $post_id );
		$paths    = [];

		if ( $file ) {
			$paths[] = self::relative( $file, $base_dir );
			if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
				foreach ( $metadata['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$paths[] = self::relative( path_join( dirname( $file ), $size['file'] ), $base_dir );
					}
				}
			}
		}
		if ( $paths ) {
			$this->files_to_delete[ $post_id ] = array_values( array_unique( $paths ) );
		}
	}

	/**
	 * "Fake delete" (filter media_overwrite_is_fake_delete, CT Media Overwrite by Filename 8.x):
	 * only thumbnails are deleted, the main file is kept.
	 */
	public function delete( $attachment_id ) {
		$buckets = array_filter( CT_Media_S3_Buckets::active_for_blog(), function ( $b ) {
			return ! empty( $b['delete_objects'] );
		} );

		if ( isset( $this->files_to_delete[ $attachment_id ] ) ) {
			$paths = $this->files_to_delete[ $attachment_id ];
			unset( $this->files_to_delete[ $attachment_id ] );
		} else {
			$paths = $this->paths_from_database( $attachment_id );
		}
		if ( ! $buckets || ! $paths ) {
			return;
		}

		$is_fake_delete = apply_filters( 'media_overwrite_is_fake_delete', false );
		if ( $is_fake_delete ) {
			error_log( 'S3 Delete: Fake delete detected for attachment ' . $attachment_id . ' - will preserve main file' );
			$paths = array_values( array_filter( $paths, [ __CLASS__, 'is_thumbnail' ] ) );
		}

		$jobs = [];
		foreach ( $buckets as $id => $b ) {
			foreach ( $paths as $p ) {
				if ( $p !== '' ) {
					$jobs[] = [ 'bucket' => $id, 'key' => CT_Media_S3_Buckets::object_key( $b, $p ) ];
				}
			}
		}
		$this->run( $buckets, $jobs, 'delete' );
	}

	/** Thumbnails contain "-{width}x{height}." in the file name, e.g. image-300x200.jpg */
	public static function is_thumbnail( $path ) {
		return (bool) preg_match( '/-\d+x\d+\./', $path );
	}

	/** Fallback: read the paths straight from the database. */
	private function paths_from_database( $attachment_id ) {
		global $wpdb;
		$paths     = [];
		$file_path = $wpdb->get_var( $wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attached_file'",
			$attachment_id
		) );
		if ( ! $file_path ) {
			return $paths;
		}
		$paths[]  = ltrim( str_replace( '\\', '/', $file_path ), '/' );
		$metadata = maybe_unserialize( $wpdb->get_var( $wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attachment_metadata'",
			$attachment_id
		) ) );
		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$dir = dirname( $paths[0] );
			foreach ( $metadata['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[] = ltrim( ( $dir === '.' ? '' : $dir . '/' ) . $size['file'], '/' );
				}
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/* ---------------------------------------------------------------------
	 * Runner: parallel requests, per-bucket result, logging
	 * ------------------------------------------------------------------- */

	/**
	 * @param array  $buckets bucket records keyed by id
	 * @param array  $jobs    [ ['bucket'=>id, 'key'=>..., 'file'=>... (upload)] ]
	 * @param string $mode    'upload' | 'delete'
	 */
	private function run( array $buckets, array $jobs, $mode ) {
		$results = [];
		$clients = [];
		foreach ( $buckets as $id => $b ) {
			$results[ $id ] = [ 'ok' => 0, 'fail' => 0, 'error' => '' ];
			$c              = CT_Media_S3_Buckets::client( $b );
			if ( is_wp_error( $c ) ) {
				$results[ $id ]['error'] = $c->get_error_message();
				error_log( "S3 {$mode} Error [{$b['label']}]: " . $c->get_error_message() );
			} else {
				$clients[ $id ] = $c;
			}
		}

		foreach ( $jobs as $i => $job ) {
			if ( ! isset( $clients[ $job['bucket'] ] ) ) {
				$results[ $job['bucket'] ]['fail']++;
				unset( $jobs[ $i ] );
			}
		}

		foreach ( array_chunk( array_values( $jobs ), self::CONCURRENCY ) as $chunk ) {
			$promises = [];
			foreach ( $chunk as $i => $job ) {
				$b      = $buckets[ $job['bucket'] ];
				$client = $clients[ $job['bucket'] ];
				try {
					if ( $mode === 'upload' ) {
						$args = [
							'Bucket'      => $b['bucket'],
							'Key'         => $job['key'],
							'SourceFile'  => $job['file'],
							'ContentType' => self::mime( $job['file'] ),
						];
						if ( $b['acl'] !== '' ) {
							$args['ACL'] = $b['acl'];
						}
						$promises[ $i ] = $client->putObjectAsync( $args );
					} else {
						$promises[ $i ] = $client->deleteObjectAsync( [ 'Bucket' => $b['bucket'], 'Key' => $job['key'] ] );
					}
				} catch ( \Throwable $e ) {
					$promises[ $i ] = \GuzzleHttp\Promise\Create::rejectionFor( $e );
				}
			}

			$settled = PromiseUtils::settle( $promises )->wait();

			foreach ( $settled as $i => $res ) {
				$job   = $chunk[ $i ];
				$label = $buckets[ $job['bucket'] ]['label'];
				$verb  = $mode === 'upload' ? 'Upload' : 'Delete';
				if ( $res['state'] === 'fulfilled' ) {
					$results[ $job['bucket'] ]['ok']++;
					error_log( "S3 {$verb} Success [{$label}]: {$job['key']}" );
				} else {
					$reason = $res['reason'];
					$msg    = $reason instanceof \Throwable ? CT_Media_S3_Buckets::error_text( $reason ) : (string) $reason;
					$results[ $job['bucket'] ]['fail']++;
					$results[ $job['bucket'] ]['error'] = $msg . ' - ' . $job['key'];
					error_log( "S3 {$verb} Error [{$label}]: {$msg} - Key: {$job['key']}" );
				}
			}
		}

		CT_Media_S3_Buckets::record_status( $results );
	}

	private static function relative( $file, $base_dir ) {
		$file     = str_replace( '\\', '/', $file );
		$base_dir = rtrim( str_replace( '\\', '/', $base_dir ), '/' );
		if ( strpos( $file, $base_dir . '/' ) === 0 ) {
			$file = substr( $file, strlen( $base_dir ) + 1 );
		}
		return ltrim( $file, '/' );
	}

	private static function mime( $file ) {
		$type = wp_check_filetype( $file );
		if ( ! empty( $type['type'] ) ) {
			return $type['type'];
		}
		$m = function_exists( 'mime_content_type' ) ? mime_content_type( $file ) : false;
		return $m ? $m : 'application/octet-stream';
	}
}
