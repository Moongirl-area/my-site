<?php
/**
 * آرشیو درخواست‌های قدیمی بنیان‌گذار. ثبت درخواست بدون پرداخت غیرفعال است.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', function () {
	register_post_type( 'sp_lead', array(
		'labels'          => array(
			'name'          => 'درخواست‌های قدیمی پرو ویژه',
			'singular_name' => 'درخواست',
			'menu_name'     => 'درخواست‌ها',
			'edit_item'     => 'درخواست',
		),
		'public'          => false,
		'show_ui'         => true,
		'show_in_menu'    => 'soodpaz',
		'supports'        => array( 'title' ),
		'capability_type' => 'post',
		'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
		'map_meta_cap'    => true,
	) );
} );

function sp_lead_fields() {
	return array(
		'mobile'    => 'موبایل',
		'kitchen'   => 'آشپزخونه',
		'city'      => 'شهر',
		'instagram' => 'اینستاگرام',
		'note'      => 'توضیح',
	);
}

/* ستون‌های فهرست درخواست‌ها */
add_filter( 'manage_sp_lead_posts_columns', function () {
	return array( 'cb' => '<input type="checkbox">', 'title' => 'نام', 'mobile' => 'موبایل', 'kitchen' => 'آشپزخونه', 'city' => 'شهر', 'instagram' => 'اینستاگرام', 'date' => 'تاریخ' );
} );
add_action( 'manage_sp_lead_posts_custom_column', function ( $col, $post_id ) {
	echo esc_html( get_post_meta( $post_id, '_sp_' . $col, true ) );
}, 10, 2 );

/* نمایش جزئیات در صفحه‌ی ویرایش */
add_action( 'add_meta_boxes_sp_lead', function () {
	add_meta_box( 'sp_lead_info', 'اطلاعات', function ( $post ) {
		echo '<table class="form-table">';
		foreach ( sp_lead_fields() as $key => $label ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( get_post_meta( $post->ID, '_sp_' . $key, true ) ) ) . '</td></tr>';
		}
		echo '</table>';
	} );
} );

/* مسیر قدیمی فرم: دیگر رزرو جدید ایجاد نمی‌کند و اطلاعاتی ذخیره نمی‌شود. */
add_action( 'admin_post_nopriv_sp_founder', 'sp_handle_founder_form' );
add_action( 'admin_post_sp_founder', 'sp_handle_founder_form' );

function sp_handle_founder_form() {
	wp_safe_redirect( sp_url( 'founders' ) . '#join', 303 );
	exit;
}
