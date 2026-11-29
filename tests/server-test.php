<?php
/**
 * Integration test, run on a TEST site with WP-CLI:
 *   wp eval-file tests/server-test.php --user=<admin> --allow-root
 * Needs: plugin active, legacy config imported (bucket id "legacy").
 * Writes only under the prefixes _test-ct-s3/ and _test-ct-s3b/ and deletes what it writes.
 * Env: CT_S3_TEST_SECOND_ENDPOINT / _REGION (second bucket, same bucket name + keys as legacy).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['ct_pass'] = 0;
$GLOBALS['ct_fail'] = 0;
function ct_t( $name, $cond, $extra = '' ) {
		if ( $cond ) {
		$GLOBALS['ct_pass']++;
		echo "PASS  $name\n";
	} else {
		$GLOBALS['ct_fail']++;
		echo "FAIL  $name $extra\n";
	}
}
function ct_exists( $b, $rel ) {
	$c = CT_Media_S3_Buckets::client( $b );
	return $c->doesObjectExistV2( $b['bucket'], CT_Media_S3_Buckets::object_key( $b, $rel ) );
}
function ct_make_image( $path ) {
	$im = imagecreatetruecolor( 1400, 900 );
	imagefill( $im, 0, 0, imagecolorallocate( $im, wp_rand( 0, 255 ), 120, 200 ) );
	imagejpeg( $im, $path, 80 );
	imagedestroy( $im );
}
function ct_upload( $name ) {
	$tmp = get_temp_dir() . $name;
	ct_make_image( $tmp );
	$id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0 );
	return $id;
}
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

// 1. Crypto
$enc = CT_Media_S3_Crypto::encrypt( 'abc-secret' );
ct_t( 'crypto round trip', CT_Media_S3_Crypto::decrypt( $enc ) === 'abc-secret' && strpos( $enc, 'abc' ) === false );
ct_t( 'crypto garbage -> false', CT_Media_S3_Crypto::decrypt( 'ctenc:v1:AAAA' ) === false && CT_Media_S3_Crypto::decrypt( 'plain' ) === false );

// 2. Legacy import
$legacy = CT_Media_S3_Buckets::get( 'legacy' );
ct_t( 'legacy imported', is_array( $legacy ) && $legacy['source'] === 'legacy' && $legacy['sites'] === 'all' );
$cfg = CT_Media_S3_Buckets::read_legacy_config();
ct_t( 'legacy secret encrypted + decrypts', $legacy && $legacy['secret'] !== $cfg['SECRET_KEY'] && CT_Media_S3_Crypto::decrypt( $legacy['secret'] ) === $cfg['SECRET_KEY'] );
ct_t( 'legacy prefix set to _test-ct-s3 for testing', $legacy && $legacy['prefix'] === '_test-ct-s3' );
if ( ! $legacy || $legacy['prefix'] !== '_test-ct-s3' ) {
	echo "ABORT: legacy bucket must have prefix _test-ct-s3 before testing uploads\n";
	return;
}

// 3. Validation
$base = [
	'label' => '', 'endpoint' => getenv( 'CT_S3_TEST_SECOND_ENDPOINT' ), 'region' => getenv( 'CT_S3_TEST_SECOND_REGION' ),
	'bucket' => $cfg['BUCKET'], 'access_key' => $cfg['ACCESS_KEY'], 'secret' => $cfg['SECRET_KEY'],
	'acl' => 'public-read', 'path_style' => '1', 'prefix' => '/_test-ct-s3b/', 'delete_objects' => '1', 'sites_mode' => 'all',
];
$bad = CT_Media_S3_Buckets::from_input( array_merge( $base, [ 'endpoint' => 'not a url', 'bucket' => 'Bad_Bucket', 'acl' => 'x' ] ) );
ct_t( 'validation rejects bad input', is_wp_error( $bad ) && substr_count( $bad->get_error_message(), "\n" ) >= 2, is_wp_error( $bad ) ? $bad->get_error_message() : '' );
$dup = CT_Media_S3_Buckets::from_input( array_merge( $base, [ 'endpoint' => $legacy['endpoint'], 'region' => $legacy['region'], 'prefix' => '_test-ct-s3' ] ) );
ct_t( 'validation rejects duplicate target', is_wp_error( $dup ) );
$noscheme = CT_Media_S3_Buckets::from_input( array_merge( $base, [ 'endpoint' => preg_replace( '#^https://#', '', $base['endpoint'] ) ] ) );
ct_t( 'endpoint without https:// normalized', ! is_wp_error( $noscheme ) && $noscheme['endpoint'] === $base['endpoint'] && $noscheme['prefix'] === '_test-ct-s3b' );

// 4. Connection test
$wrong = CT_Media_S3_Buckets::from_input( array_merge( $base, [ 'secret' => 'wrong-secret' ] ) );
$r     = CT_Media_S3_Buckets::test( $wrong );
ct_t( 'test fails with wrong secret', ! $r['ok'], wp_json_encode( $r ) );
echo '      -> ' . ( $r['steps'][0]['msg'] ?? '' ) . "\n";
$r = CT_Media_S3_Buckets::test( $legacy );
ct_t( 'test OK for legacy bucket', $r['ok'], wp_json_encode( $r ) );

// 5. Add second bucket
$second = CT_Media_S3_Buckets::from_input( $base );
$r      = CT_Media_S3_Buckets::test( $second );
ct_t( 'test OK for second bucket', $r['ok'], wp_json_encode( $r ) );
CT_Media_S3_Buckets::put( CT_Media_S3_Buckets::prepare_for_storage( $second ) );
$second = CT_Media_S3_Buckets::get( $second['id'] );
ct_t( 'second bucket stored without plain secret', $second && ! isset( $second['secret_plain'] ) && strpos( $second['secret'], 'ctenc:v1:' ) === 0 );
ct_t( 'edit with empty secret keeps stored secret', ! is_wp_error( CT_Media_S3_Buckets::from_input( array_merge( $base, [ 'secret' => '' ] ), $second ) ) );

// 6. Upload -> both buckets
$t0  = microtime( true );
$id  = ct_upload( 'ct-s3-test-' . time() . '.jpg' );
$dt  = round( microtime( true ) - $t0, 2 );
ct_t( 'attachment created', ! is_wp_error( $id ), is_wp_error( $id ) ? $id->get_error_message() : '' );
$rel   = get_post_meta( $id, '_wp_attached_file', true );
$meta  = wp_get_attachment_metadata( $id );
$dir   = dirname( $rel );
$rels  = [ $rel ];
foreach ( $meta['sizes'] as $s ) {
	$rels[] = $dir . '/' . $s['file'];
}
$rels = array_values( array_unique( $rels ) );
echo "      upload of " . count( $rels ) . " files x 2 buckets took {$dt}s ($rel)\n";
foreach ( [ 'legacy' => $legacy, 'second' => $second ] as $n => $b ) {
	$missing = array_filter( $rels, function ( $r ) use ( $b ) { return ! ct_exists( $b, $r ); } );
	ct_t( "all files on $n bucket", ! $missing, implode( ',', $missing ) );
}
$st = CT_Media_S3_Buckets::all_status();
ct_t( 'status recorded', ! empty( $st['legacy']['last_ok'] ) && ! empty( $st[ $second['id'] ]['last_ok'] ) );

// 7. Disabled bucket + site filter
$second['enabled'] = false;
CT_Media_S3_Buckets::put( $second );
$id2  = ct_upload( 'ct-s3-test2-' . time() . '.jpg' );
$rel2 = get_post_meta( $id2, '_wp_attached_file', true );
ct_t( 'disabled bucket skipped', ct_exists( $legacy, $rel2 ) && ! ct_exists( $second, $rel2 ) );
$second['enabled'] = true;
$second['sites']   = [ 999 ];
CT_Media_S3_Buckets::put( $second );
wp_update_attachment_metadata( $id2, wp_get_attachment_metadata( $id2 ) );
ct_t( 'bucket for other site skipped', ! ct_exists( $second, $rel2 ) );
$second['sites'] = 'all';
CT_Media_S3_Buckets::put( $second );

// 8. Re-upload (overwrite flow) now reaches the second bucket
wp_update_attachment_metadata( $id2, wp_get_attachment_metadata( $id2 ) );
ct_t( 're-upload via wp_update_attachment_metadata', ct_exists( $second, $rel2 ) );

// 9. Fake delete keeps the main file
add_filter( 'media_overwrite_is_fake_delete', '__return_true' );
wp_delete_attachment( $id2, true );
remove_filter( 'media_overwrite_is_fake_delete', '__return_true' );
ct_t( 'fake delete keeps main file', ct_exists( $legacy, $rel2 ) && ct_exists( $second, $rel2 ) );
// cleanup main file of id2 directly
foreach ( [ $legacy, $second ] as $b ) {
	CT_Media_S3_Buckets::client( $b )->deleteObject( [ 'Bucket' => $b['bucket'], 'Key' => CT_Media_S3_Buckets::object_key( $b, $rel2 ) ] );
}

// 10. Real delete removes everything
wp_delete_attachment( $id, true );
foreach ( [ 'legacy' => $legacy, 'second' => $second ] as $n => $b ) {
	$left = array_filter( $rels, function ( $r ) use ( $b ) { return ct_exists( $b, $r ); } );
	ct_t( "delete removed all files on $n bucket", ! $left, implode( ',', $left ) );
}

// 11. Broken secret -> logged error, upload of other buckets still works
$broken           = $second;
$broken['secret'] = 'ctenc:v1:broken';
$broken['updated']++;
CT_Media_S3_Buckets::put( $broken );
$id3  = ct_upload( 'ct-s3-test3-' . time() . '.jpg' );
$rel3 = get_post_meta( $id3, '_wp_attached_file', true );
$st   = CT_Media_S3_Buckets::all_status();
ct_t( 'broken bucket does not block others', ct_exists( $legacy, $rel3 ) && ! empty( $st[ $second['id'] ]['last_error'] ) );
wp_delete_attachment( $id3, true );
ct_t( 'cleanup id3', ! ct_exists( $legacy, $rel3 ) );

// 12. Admin page renders
require_once CT_MEDIA_S3_DIR . '/includes/class-ct-media-s3-admin.php';
$admin = new CT_Media_S3_Admin();
ob_start();
$admin->render();
$html = ob_get_clean();
ob_start();
$admin->render( true );
$ro = ob_get_clean();
ct_t( 'read-only page has no form/actions', strpos( $ro, 'ct-s3-form' ) === false && strpos( $ro, 'ct-s3-delete' ) === false && strpos( $ro, 'ct-s3-badge' ) !== false );
ct_t( 'admin page renders',strpos( $html, 'ct-s3-form' ) !== false && strpos( $html, $cfg['SECRET_KEY'] ) === false && strpos( $html, $broken['secret'] ) === false );

// Remove the second bucket again
CT_Media_S3_Buckets::delete( $second['id'] );
ct_t( 'second bucket deleted from list', CT_Media_S3_Buckets::get( $second['id'] ) === null );

echo "\n{$GLOBALS['ct_pass']} passed, {$GLOBALS['ct_fail']} failed\n";
