<?php
/**
 * سودپز: آپدیت‌هایی که فایل نصب ندارند
 * Path: theme/inc/admin-updates.php
 *
 * بعضی افزونه‌های پولی که از بازارچه‌های ایرانی (RTL-Theme، نوین وردپرس و مانند آن) آمده‌اند،
 * یک «نسخه‌ی جدید» به وردپرس معرفی می‌کنند ولی آدرس فایل نصب (package) را خالی می‌گذارند،
 * چون آن نسخه فقط با خرید یا لایسنس قابل دریافت است.
 *
 * نتیجه‌اش در صفحه‌ی به‌روزرسانی این می‌شد:
 *   - An error occurred while updating ...: Update package not available.
 *   - Deprecated: preg_match()/file_exists(): Passing null ... class-wp-upgrader.php
 *
 * این فایل چنین موردهایی را از صف به‌روزرسانی برمی‌دارد تا وردپرس دیگر تلاش نکند نصبشان کند،
 * و به‌جایش زیر ردیفِ همان افزونه یک یادداشت فارسی نشان می‌دهد تا چیزی پنهان نماند.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * فهرست افزونه‌هایی که آپدیتشان فایل نصب ندارد (برای نمایش یادداشت در جدول افزونه‌ها).
 */
function soodpaz_packageless_updates( $add = null ) {
	static $list = array();

	if ( is_array( $add ) ) {
		$list[ $add['file'] ] = $add['version'];
	}

	return $list;
}

/**
 * حذف آپدیت‌های بدون فایل نصب از ترنزینت به‌روزرسانی افزونه‌ها.
 */
function soodpaz_drop_packageless_updates( $value ) {
	if ( ! is_object( $value ) || empty( $value->response ) || ! is_array( $value->response ) ) {
		return $value;
	}

	foreach ( $value->response as $file => $data ) {
		$package = '';
		if ( is_object( $data ) && isset( $data->package ) ) {
			$package = trim( (string) $data->package );
		} elseif ( is_array( $data ) && isset( $data['package'] ) ) {
			$package = trim( (string) $data['package'] );
		}

		if ( '' !== $package ) {
			continue;
		}

		$version = '';
		if ( is_object( $data ) && isset( $data->new_version ) ) {
			$version = (string) $data->new_version;
		} elseif ( is_array( $data ) && isset( $data['new_version'] ) ) {
			$version = (string) $data['new_version'];
		}

		soodpaz_packageless_updates( array( 'file' => $file, 'version' => $version ) );
		unset( $value->response[ $file ] );
	}

	return $value;
}
add_filter( 'site_transient_update_plugins', 'soodpaz_drop_packageless_updates', 20 );

/**
 * یادداشت زیر ردیف افزونه‌ای که آپدیتش فقط با خرید/لایسنس به دست می‌آید.
 */
function soodpaz_packageless_update_row( $plugin_file, $plugin_data, $status ) {
	$list = soodpaz_packageless_updates();

	if ( ! isset( $list[ $plugin_file ] ) ) {
		return;
	}

	$columns = 4;
	if ( isset( $GLOBALS['wp_list_table'] ) && is_object( $GLOBALS['wp_list_table'] )
		&& method_exists( $GLOBALS['wp_list_table'], 'get_column_count' ) ) {
		$columns = (int) $GLOBALS['wp_list_table']->get_column_count();
	}

	$version = $list[ $plugin_file ];
	$text    = $version
		? sprintf( 'نسخه‌ی %s این افزونه معرفی شده، ولی فروشنده فایل نصب را از راه وردپرس نمی‌دهد.', esc_html( $version ) )
		: 'برای این افزونه یک نسخه‌ی تازه معرفی شده، ولی فروشنده فایل نصب را از راه وردپرس نمی‌دهد.';

	echo '<tr class="plugin-update-tr active soodpaz-no-package"><td colspan="' . (int) $columns . '" class="plugin-update colspanchange">';
	echo '<div class="update-message notice inline notice-warning notice-alt"><p style="direction:rtl;text-align:right">';
	echo esc_html( wp_strip_all_tags( $text ) );
	echo ' به‌روزرسانی خودکارش همیشه خطای «Update package not available» می‌داد، برای همین از صف به‌روزرسانی برداشته شد. اگر لایسنسش را داری، فایل را از فروشنده بگیر و از «افزونه‌ها ← افزودن ← بارگذاری افزونه» نصب کن.';
	echo '</p></div></td></tr>';
}
add_action( 'after_plugin_row', 'soodpaz_packageless_update_row', 10, 3 );
