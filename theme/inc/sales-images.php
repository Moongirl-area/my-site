<?php
defined( 'ABSPATH' ) || exit;

function sp_sm_tokens( $d ) {
	return array_unique( array_diff( array_merge(
		array( $d['logo'] ?? '', $d['cover'] ?? '' ), array_column( $d['products'] ?? array(), 'image' )
	), array( '' ) ) );
}
function sp_sm_owns_images( $uid, $draft ) {
	global $wpdb;
	$tokens = sp_sm_tokens( $draft );
	if ( ! $tokens ) return true;
	$owned = $wpdb->get_col( $wpdb->prepare( "SELECT token FROM {$wpdb->prefix}sp_sales_images WHERE owner=%d", $uid ) );
	return ! array_diff( $tokens, $owned );
}
function sp_sm_image_url( $token ) {
	return home_url( '/menu/image/' . $token . '.jpg' );
}
function sp_sm_upload( $request, $uid ) {
	global $wpdb;
	$table = $wpdb->prefix.'sp_sales_images';
	$file = $request->get_file_params()['photo'] ?? null;
	if ( ! $file || $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ||
		filesize( $file['tmp_name'] ) > 4 * MB_IN_BYTES ) return sp_sm_error( 'عکس باید کمتر از ۴ مگابایت باشه.', 413 );
	$size = @getimagesize( $file['tmp_name'] );
	if ( ! $size || ! in_array( $size[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP ), true ) ||
		$size[0] * $size[1] > 16000000 || max( $size[0], $size[1] ) > 8000 )
		return sp_sm_error( 'عکس JPG، PNG یا WebP تا ۱۶ مگاپیکسل انتخاب کن.' );
	$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE owner=%d", $uid ) );
	if ( $total >= 4 * ( sp_sm_config()['limit'] + 2 ) || ! sp_sm_allow( 'uploads'.$uid, 40, HOUR_IN_SECONDS ) )
		return sp_sm_error( 'سقف بارگذاری پر شده. بعداً دوباره امتحان کن.', 429 );
	// Re-encode pixels only. Never serve the submitted bytes, filename or metadata.
	if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) )
		return sp_sm_error( 'امکان پردازش عکس روی سرور فعال نیست.', 503 );
	$src = @imagecreatefromstring( file_get_contents( $file['tmp_name'] ) );
	if ( ! $src ) return sp_sm_error( 'عکس خوانده نشد.' );
	$scale = min( 1, ( 'cover' === $request['kind'] ? 1280 : 600 ) / max( $size[0], $size[1] ) );
	$w = max( 1, (int) round( $size[0]*$scale ) );
	$h = max( 1, (int) round( $size[1]*$scale ) );
	$out = imagecreatetruecolor( $w, $h );
	imagefill( $out, 0, 0, imagecolorallocate( $out, 255, 247, 236 ) );
	imagecopyresampled( $out, $src, 0, 0, 0, 0, $w, $h, $size[0], $size[1] );
	// Normalize common phone camera rotations before dropping EXIF.
	if ( IMAGETYPE_JPEG === $size[2] && function_exists( 'exif_read_data' ) ) {
		$exif = @exif_read_data( $file['tmp_name'], 'IFD0' );
		$degrees = array( 3=>180, 6=>-90, 8=>90 );
		$angle = $degrees[ $exif['Orientation'] ?? 1 ] ?? 0;
		if ( $angle ) $out = imagerotate( $out, $angle, 0 );
	}
	ob_start();
	imagejpeg( $out, null, 82 );
	$jpeg = ob_get_clean();
	$token = bin2hex( random_bytes( 16 ) );
	if ( ! $jpeg || ! $wpdb->insert( $table, array( 'token'=>$token, 'owner'=>$uid, 'created'=>gmdate( 'Y-m-d H:i:s' ), 'jpeg'=>$jpeg ) ) )
		return sp_sm_error( 'ذخیره عکس انجام نشد.', 500 );
	return array( 'token'=>$token );
}
function sp_sm_serve_image( $token ) {
	global $wpdb;
	$table = $wpdb->prefix.'sp_sales_images';
	$uid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT owner FROM $table WHERE token=%s", $token ) );
	if ( ! $uid || ! sp_sm_enabled( $uid ) ) sp_sm_missing();
	if ( $uid !== get_current_user_id() ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT snapshot FROM {$wpdb->prefix}sp_sales_menus WHERE owner=%d AND active=1 AND blocked=0", $uid ) );
		if ( ! $row || ! in_array( $token, sp_sm_tokens( json_decode( $row->snapshot, true ) ), true ) ) sp_sm_missing();
	}
	status_header( 200 );
	header( 'Content-Type: image/jpeg' );
	header( 'X-Robots-Tag: noindex' );
	echo $wpdb->get_var( $wpdb->prepare( "SELECT jpeg FROM $table WHERE token=%s AND owner=%d", $token, $uid ) );
	exit;
}
// Reuse the existing daily maintenance job. Keep both the current draft and the live version.
add_action( 'sp_growth_cleanup', function () {
	global $wpdb;
	$table = $wpdb->prefix.'sp_sales_images';
	$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
	$owners = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT owner FROM $table WHERE created < %s", $cutoff ) );
	foreach ( $owners as $uid ) {
		$row = sp_sm_row( $uid );
		$keep = array_merge( sp_sm_tokens( json_decode( $row['draft'] ?? '[]', true ) ), sp_sm_tokens( json_decode( $row['snapshot'] ?? '[]', true ) ) );
		$all = $wpdb->get_col( $wpdb->prepare( "SELECT token FROM $table WHERE owner=%d AND created < %s", $uid, $cutoff ) );
		foreach ( array_diff( $all, $keep ) as $token ) $wpdb->delete( $table, array( 'token'=>$token, 'owner'=>$uid ) );
	}
} );
