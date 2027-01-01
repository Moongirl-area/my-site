<?php
/** Sales menu. Never expose a draft or a calculator record to a visitor. */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/sales-schema.php';
require_once __DIR__ . '/sales-images.php';
require_once __DIR__ . '/sales-public.php';
require_once __DIR__ . '/sales-admin.php';

function sp_sm_config() {
	return wp_parse_args( get_option( 'sp_sm_config', array() ), array( 'mode' => 'off', 'owners' => array(), 'limit' => 20 ) );
}
function sp_sm_enabled( $uid ) {
	$c = sp_sm_config();
	return '1' === get_option( 'sp_sm_schema' ) && ( 'all' === $c['mode'] ||
		( 'pilot' === $c['mode'] && in_array( (int) $uid, $c['owners'], true ) ) );
}
function sp_sm_row( $uid ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sp_sales_menus WHERE owner=%d", $uid ), ARRAY_A );
}
function sp_sm_url( $slug = '' ) {
	return home_url( '/menu/' . ( $slug ? $slug . '/' : '' ) );
}
function sp_sm_units() {
	return array_values( array_unique( array_merge(
		array( 'عدد', 'کیلوگرم', 'گرم', 'پرس', 'بسته', 'دیس' ),
		array_diff( sp_yield_units(), array( 'کیلو', 'قیمت توافقی' ) )
	) ) );
}
/** A custom unit is a short plain-text measure, never markup or a price mode. */
function sp_sm_sale_unit( $value ) {
	if ( ! is_string( $value ) ) return '';
	$value = trim( $value );
	if ( 'قیمت توافقی' === $value ) return ''; // Legacy retention is handled separately.
	if ( in_array( $value, sp_sm_units(), true ) ) return $value;
	return preg_match( '~^[\p{L}\p{N}][\p{L}\p{M}\p{N} \x{200C}\x{200D}\-/()]{0,29}$~uD', $value ) ? $value : '';
}
function sp_sm_text( $value, $length = 80 ) {
	return is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, $length ) : '';
}
function sp_sm_error( $message, $status = 400 ) {
	return new WP_Error( 'sales_menu', $message, array( 'status' => $status ) );
}
function sp_sm_allow( $key, $limit, $seconds = 60 ) {
	$key = 'sp_sm_' . wp_hash( $key . '|' . floor( time() / $seconds ) );
	$count = (int) get_transient( $key );
	if ( $count >= $limit ) return false;
	set_transient( $key, $count + 1, $seconds );
	return true;
}

/** Use exactly the same reference snapshot and recipe entitlement as the calculator. */
function sp_sm_recipes( $uid ) {
	list( $plan, $store, $prices, $ingredients, $units ) = sp_v1_cost_context( $uid );
	$free = 'free' === $plan ? sp_free_setup( $uid ) : null;
	$result = array();
	foreach ( (array) ( $store['recipes'] ?? array() ) as $id => $recipe ) {
		if ( ! is_array( $recipe ) || ( null !== $free && (string) $id !== $free ) ) continue;
		$s = sp_v1_radar_cost( $recipe, $store, $prices, $ingredients, $units );
		$unit = 'کیلو' === $s['unit'] ? 'کیلوگرم' : $s['unit'];
		if ( 'incomplete' === $s['state'] || $s['recommended'] <= 0 || ! in_array( $unit, sp_sm_units(), true ) ) continue;
		$result[ $id ] = array(
			'name' => sp_sm_text( $recipe['name'] ?? '' ), 'price' => $s['recommended'], 'current' => $s['sale'],
			'unit' => $unit, 'cost' => $s['cost'],
		);
	}
	return $result;
}

/** Presets only: no user-supplied CSS or markup. */
function sp_sm_themes() {
	return array(
		'classic'=>array( 'label'=>'کلاسیک کرم', 'ink'=>'#70412D', 'wash'=>'#FFF7ED', 'accent'=>'#E7B68E', 'dark'=>false ),
		'berry'=>array( 'label'=>'تمشکی', 'ink'=>'#9E2F45', 'wash'=>'#F8C8D8', 'accent'=>'#D93669', 'dark'=>false ),
		'blush'=>array( 'label'=>'صورتی پاستلی', 'ink'=>'#78334E', 'wash'=>'#FFE6F1', 'accent'=>'#F6A4C8', 'dark'=>false ),
		'chocolate'=>array( 'label'=>'شکلات تلخ', 'ink'=>'#3B2418', 'wash'=>'#291B16', 'accent'=>'#E9B879', 'dark'=>true ),
		'caramel'=>array( 'label'=>'کارامل و هلویی', 'ink'=>'#75401B', 'wash'=>'#FFDFBA', 'accent'=>'#D88E49', 'dark'=>false ),
		'saffron'=>array( 'label'=>'زعفرانی', 'ink'=>'#694200', 'wash'=>'#FFF0A3', 'accent'=>'#F0B500', 'dark'=>false ),
		'terracotta'=>array( 'label'=>'آجری مدیترانه‌ای', 'ink'=>'#803422', 'wash'=>'#F7C6B3', 'accent'=>'#D86A49', 'dark'=>false ),
		'cherry'=>array( 'label'=>'آلبالویی مخملی', 'ink'=>'#64152A', 'wash'=>'#2B0D18', 'accent'=>'#F7A4B5', 'dark'=>true ),
		'olive'=>array( 'label'=>'زیتونی', 'ink'=>'#41491D', 'wash'=>'#E4E6AD', 'accent'=>'#A0AB42', 'dark'=>false ),
		'sage'=>array( 'label'=>'سبز مریم‌گلی', 'ink'=>'#3C5844', 'wash'=>'#DCE8D8', 'accent'=>'#8BAB92', 'dark'=>false ),
		'pistachio'=>array( 'label'=>'لیمویی پسته‌ای', 'ink'=>'#415520', 'wash'=>'#E2F6A0', 'accent'=>'#ABC94A', 'dark'=>false ),
		'forest'=>array( 'label'=>'زمردی شب', 'ink'=>'#103E30', 'wash'=>'#102A23', 'accent'=>'#A1E7BA', 'dark'=>true ),
		'mint'=>array( 'label'=>'نعنایی تازه', 'ink'=>'#185B4F', 'wash'=>'#BDF5DA', 'accent'=>'#65D3AE', 'dark'=>false ),
		'teal'=>array( 'label'=>'فیروزه‌ای ایرانی', 'ink'=>'#185367', 'wash'=>'#B5E5EF', 'accent'=>'#29B7C7', 'dark'=>false ),
		'navy'=>array( 'label'=>'سرمه‌ای شب', 'ink'=>'#1C304F', 'wash'=>'#141F38', 'accent'=>'#B5D1FF', 'dark'=>true ),
		'sky'=>array( 'label'=>'آبی آسمانی', 'ink'=>'#294F87', 'wash'=>'#D0E8FF', 'accent'=>'#70B6FF', 'dark'=>false ),
		'lavender'=>array( 'label'=>'یاسی', 'ink'=>'#56357F', 'wash'=>'#E8D9FF', 'accent'=>'#B69AFA', 'dark'=>false ),
		'plum'=>array( 'label'=>'آلویی لوکس', 'ink'=>'#482052', 'wash'=>'#291732', 'accent'=>'#E2B8FF', 'dark'=>true ),
		'sand'=>array( 'label'=>'شنی و بژ', 'ink'=>'#5B4937', 'wash'=>'#E5D8C4', 'accent'=>'#B59B73', 'dark'=>false ),
		'mono'=>array( 'label'=>'سفید و مشکی', 'ink'=>'#292C30', 'wash'=>'#F6F6F6', 'accent'=>'#92979E', 'dark'=>false ),
		'noir'=>array( 'label'=>'مشکی و طلایی', 'ink'=>'#29251B', 'wash'=>'#111111', 'accent'=>'#F8D477', 'dark'=>true ),
		'electric'=>array( 'label'=>'آبی الکتریکی', 'ink'=>'#252F87', 'wash'=>'#D3D8FF', 'accent'=>'#4D65FA', 'dark'=>false ),
		'tangerine'=>array( 'label'=>'نارنگی پرانرژی', 'ink'=>'#7C340A', 'wash'=>'#FFD2A2', 'accent'=>'#FA8A31', 'dark'=>false ),
		'fuchsia'=>array( 'label'=>'سرخابی جسور', 'ink'=>'#8A145E', 'wash'=>'#FBC7EC', 'accent'=>'#F33AAA', 'dark'=>false ),
	);
}
function sp_sm_theme_key( $value ) {
	return is_string( $value ) && isset( sp_sm_themes()[ $value ] ) ? $value : 'classic';
}
/** Old menus have no quantity; null means stock is not counted. */
function sp_sm_stock( $item ) {
	$quantity = $item['stock'] ?? null;
	if ( null !== $quantity && ( ! is_int( $quantity ) || $quantity < 0 || $quantity > 99999 ) )
		return sp_sm_error( 'تعداد موجودی باید عدد صحیح بین صفر تا ۹۹٬۹۹۹ باشه.' );
	$available = true === ( $item['available'] ?? false );
	if ( null !== $quantity ) {
		$quantity = $available ? $quantity : 0;
		$available = $quantity > 0;
	}
	return array( 'available'=>$available, 'stock'=>$quantity );
}

/** Independent opt-in ordering methods. The JSON format needs no schema migration. */
function sp_sm_contact_keys() {
	return array( 'instagram'=>'showInstagram', 'phone'=>'showPhone', 'telegram'=>'showTelegram', 'bale'=>'showBale', 'whatsapp'=>'showWhatsapp', 'other'=>'showOther' );
}
/** Read an already persisted list; old single-string snapshots are unchanged in meaning. */
function sp_sm_other_values( $data ) {
	$values = array_key_exists( 'others', $data ) ? $data['others'] : array( $data['other'] ?? '' );
	if ( ! is_array( $values ) ) return array();
	return array_slice( array_values( array_filter( $values, function ( $value ) {
		return is_string( $value ) && '' !== trim( $value );
	} ) ), 0, 5 );
}
function sp_sm_contact_draft( $draft ) {
	if ( ! is_array( $draft ) ) return $draft;
	// Old drafts stored either telephone OR WhatsApp in the phone field.
	// Keep that exact intent rather than accidentally publishing a phone link.
	if ( ! array_key_exists( 'showWhatsapp', $draft ) && 'whatsapp' === ( $draft['channel'] ?? '' ) ) {
		$draft['showWhatsapp'] = true === ( $draft['showPhone'] ?? false );
		$draft['whatsapp'] = $draft['showWhatsapp'] ? ( $draft['phone'] ?? '' ) : '';
		$draft['showPhone'] = false;
		$draft['phone'] = '';
	}
	foreach ( sp_sm_contact_keys() as $key=>$flag ) {
		$draft[$flag] = true === ( $draft[$flag] ?? false );
		$draft[$key] = $draft[$flag] && is_string( $draft[$key] ?? null ) ? $draft[$key] : '';
	}
	$draft['others'] = $draft['showOther'] ? sp_sm_other_values( $draft ) : array();
	$draft['other'] = $draft['others'][0] ?? '';
	$draft['channel'] = 'tel';
	return $draft;
}
function sp_sm_clean_contacts( $data ) {
	// Validate the submitted list before normalizing saved/legacy data.
	$others = array();
	if ( true === ( $data['showOther'] ?? false ) ) {
		$entries = array_key_exists( 'others', $data ) ? $data['others'] : array( $data['other'] ?? '' );
		if ( ! is_array( $entries ) || array_values( $entries ) !== $entries || count( $entries ) < 1 || count( $entries ) > 5 )
			return sp_sm_error( 'بین ۱ تا ۵ راه سفارش در بخش سایر وارد کن.' );
		foreach ( $entries as $entry ) {
			if ( ! is_string( $entry ) || mb_strlen( trim( $entry ) ) > 180 || '' === ( $entry = sp_sm_text( $entry, 180 ) ) )
				return sp_sm_error( 'هر راه سفارشِ سایر باید متن غیرخالی و حداکثر ۱۸۰ کاراکتر باشه.' );
			$others[] = $entry;
		}
	}
	$data = sp_sm_contact_draft( $data );
	$d = array( 'channel'=>'tel' );
	foreach ( sp_sm_contact_keys() as $key=>$flag ) {
		$d[$key] = '';
		$d[$flag] = false;
		if ( ! $data[$flag] ) continue; // Never store or publish an unchecked method.
		$value = 'other' === $key ? ( $others[0] ?? '' ) : sp_sm_text( $data[$key], 120 );
		if ( 'instagram' === $key ) {
			$value = rtrim( preg_replace( '~^(?:https://(?:www\.)?instagram\.com/|@)~i', '', $value ), '/' );
			if ( ! preg_match( '/^(?!.*\.\.)[a-z0-9_](?:[a-z0-9_.]{0,28}[a-z0-9_])?$/iD', $value ) )
				return sp_sm_error( 'شناسه اینستاگرام معتبر نیست.' );
		} elseif ( 'phone' === $key || 'whatsapp' === $key ) {
			$value = sp_en_digits( $value );
			if ( ! preg_match( '/^\+?[0-9 -]+$/D', $value ) || ! ( $value = sp_norm_mobile( $value ) ) )
				return sp_sm_error( 'whatsapp' === $key ? 'شماره واتساپ رو بررسی کن.' : 'شماره موبایل رو بررسی کن.' );
		} elseif ( 'telegram' === $key || 'bale' === $key ) {
			$domain = 'telegram' === $key ? 't\.me|telegram\.me' : 'ble\.ir';
			$value = rtrim( preg_replace( '~^(?:https://(?:www\.)?(?:'.$domain.')/|@)~i', '', $value ), '/' );
			if ( ! preg_match( '/^[a-z0-9_]{3,64}$/iD', $value ) )
				return sp_sm_error( 'telegram' === $key ? 'شناسه تلگرام رو با حروف انگلیسی، عدد یا زیرخط وارد کن.' : 'شناسه بله رو با حروف انگلیسی، عدد یا زیرخط وارد کن.' );
		} elseif ( '' === $value ) {
			return sp_sm_error( 'راه سفارش سایر رو وارد کن.' );
		}
		$d[$key] = $value;
		$d[$flag] = true;
	}
	$d['others'] = $others;
	foreach ( sp_sm_contact_keys() as $flag ) if ( $d[$flag] ) return $d;
	return sp_sm_error( 'حداقل یک راه سفارش رو انتخاب کن.' );
}

/** Read a published snapshot, including the old mutually-exclusive phone/WhatsApp format. */
function sp_sm_public_contacts( $m ) {
	$contacts = array();
	foreach ( sp_sm_contact_keys() as $key=>$flag ) {
		$contacts[$key] = is_string( $m[$key] ?? null ) ? $m[$key] : '';
	}
	if ( ! array_key_exists( 'whatsapp', $m ) && 'whatsapp' === ( $m['channel'] ?? '' ) ) {
		$contacts['whatsapp'] = $contacts['phone'];
		$contacts['phone'] = '';
	}
	$contacts['others'] = sp_sm_other_values( $m );
	$contacts['other'] = $contacts['others'][0] ?? '';
	return $contacts;
}
function sp_sm_normalize_snapshot( $m ) {
	if ( ! is_array( $m ) ) return $m;
	$contacts = sp_sm_public_contacts( $m );
	unset( $m['channel'], $m['others'] );
	foreach ( sp_sm_contact_keys() as $key=>$flag ) unset( $m[$key] );
	return array_merge( $m, $contacts );
}

/** Validate a full draft, including the ownership of each reference. */
function sp_sm_clean( $data, $row, $uid, $recipes ) {
	if ( ! is_array( $data ) || ! is_array( $data['products'] ?? null ) ) return sp_sm_error( 'فرم ناقصه.' );
	$slug = is_string( $data['slug'] ?? null ) ? strtolower( trim( $data['slug'] ) ) : '';
	if ( ! preg_match( '/^(?=.{3,48}$)[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $slug ) ||
		preg_match( '/^(?:admin|api|www|soodpaz|support|official|login|register|dashboard|media|image|wp|menu|calculator|help|report|test)(?:-|$)/', $slug ) ||
		( $row && $row['slug'] !== $slug ) ) return sp_sm_error( 'نام لینک مجاز نیست. با حرف انگلیسی شروع کن و فقط از حروف، عدد و خط تیره استفاده کن.' );
	$d = array( 'slug' => $slug );
	foreach ( array( 'name' => 70, 'bio' => 220, 'city' => 60, 'terms' => 350 ) as $key => $length ) {
		$d[ $key ] = sp_sm_text( $data[ $key ] ?? '', $length );
	}
	if ( ! $d['name'] ) return sp_sm_error( 'نام کسب‌وکار رو وارد کن.' );
	$contacts = sp_sm_clean_contacts( $data );
	if ( is_wp_error( $contacts ) ) return $contacts;
	$d += $contacts;
	$d['cover'] = sp_sm_text( $data['cover'] ?? '' );
	$d['logo'] = sp_sm_text( $data['logo'] ?? '' );
	$d['theme'] = sp_sm_theme_key( $data['theme'] ?? null );
	if ( count( $data['products'] ) > sp_sm_config()['limit'] ) return sp_sm_error( 'تعداد محصول‌ها از سقف مجاز بیشتره.' );
	$d['products'] = array();
	$old = $row ? json_decode( $row['draft'], true ) : array();
	$existing = array_column( $old['products'] ?? array(), 'recipe' );
	$old_units = array_column( $old['products'] ?? array(), 'unit', 'recipe' );
	// Legacy unpriced products can be retained once each, but cannot be created
	// or silently reinterpreted as a priced item.
	$legacy_unpriced = array_values( array_filter( $old['products'] ?? array(), function ( $item ) {
		return 'قیمت توافقی' === ( $item['unit'] ?? '' ) && 0 === (int) ( $item['price'] ?? 0 );
	} ) );
	foreach ( $data['products'] as $item ) {
		if ( ! is_array( $item ) ) return sp_sm_error( 'محصول نامعتبره.' );
		$p = array();
		foreach ( array( 'name'=>80, 'description'=>180, 'category'=>40, 'image'=>64, 'recipe'=>100 ) as $k => $len ) {
			$p[ $k ] = sp_sm_text( $item[ $k ] ?? '', $len );
		}
		if ( ! $p['name'] ) return sp_sm_error( 'نام محصول رو بنویس.' );
		$unit = is_string( $item['unit'] ?? null ) ? trim( $item['unit'] ) : '';
		$price = $item['price'] ?? '';
		if ( 'قیمت توافقی' === $unit ) {
			$match = null;
			foreach ( $legacy_unpriced as $k=>$prior ) {
				if ( $p['recipe'] === ( $prior['recipe'] ?? '' ) && $p['name'] === ( $prior['name'] ?? '' ) &&
					$p['category'] === ( $prior['category'] ?? '' ) ) { $match = $k; break; }
			}
			if ( null === $match || ! in_array( $price, array( 0, '', null ), true ) )
				return sp_sm_error( 'قیمت توافقی فقط برای حفظ محصولات قدیمی است. واحد فروش و قیمت واقعی محصول رو مشخص کن.' );
			unset( $legacy_unpriced[$match] );
			$p['unit'] = $unit;
			$p['price'] = 0;
		} else {
			$p['unit'] = sp_sm_sale_unit( $unit );
			if ( ! $p['unit'] ) return sp_sm_error( 'واحد فروش رو انتخاب کن یا یک واحد دلخواه تا ۳۰ کاراکتر بنویس.' );
			if ( ! is_int( $price ) || $price < 1 || $price > 99999999999 )
				return sp_sm_error( 'قیمت رو به تومان و به صورت عدد مثبت بنویس.' );
			$p['price'] = $price;
		}
		$id = $p['recipe'];
		if ( '' !== $id ) {
			if ( in_array( $id, array_column( $d['products'], 'recipe' ), true ) ) return sp_sm_error( 'این دستور قبلاً به منو اضافه شده.' );
			if ( ! isset( $recipes[ $id ] ) && ! in_array( $id, $existing, true ) ) return sp_sm_error( 'دستور در دسترس نیست.', 403 );
			$linked_unit = $recipes[ $id ]['unit'] ?? ( $old_units[ $id ] ?? null );
			if ( $linked_unit !== $p['unit'] ) return sp_sm_error( 'اگه واحد فروش رو تغییر می‌دی، اول اتصال این محصول به دستور رو بردار.' );
		}
		// Preserve a legacy hidden product if an older client omits the visibility flag.
		// Explicit false is permitted only as an intentional editor change.
		$p['hidden'] = true === ( $item['hidden'] ?? false );
		if ( ! array_key_exists( 'hidden', $item ) ) {
			foreach ( $old['products'] ?? array() as $prior ) {
				if ( empty( $prior['hidden'] ) ) continue;
				if ( ( '' !== $id && $id === ( $prior['recipe'] ?? '' ) ) ||
					( '' === $id && $p['name'] === ( $prior['name'] ?? '' ) && $p['category'] === ( $prior['category'] ?? '' ) ) ) {
					$p['hidden'] = true;
					break;
				}
			}
		}
		$stock = sp_sm_stock( $item );
		if ( is_wp_error( $stock ) ) return $stock;
		$p += $stock;
		$d['products'][] = $p;
	}
	if ( ! sp_sm_owns_images( $uid, $d ) ) return sp_sm_error( 'تصویر در دسترس نیست. دوباره بارگذاری کن.' );
	return $d;
}

/** Explicit allowlist, separated from the private baseline and recipes. */
function sp_sm_snapshot( $draft ) {
	$public = array_intersect_key( $draft, array_flip( array( 'name','bio','city','terms','cover','logo','slug','theme' ) ) );
	$draft = sp_sm_contact_draft( $draft );
	foreach ( sp_sm_contact_keys() as $key=>$flag ) $public[$key] = $draft[$key];
	$public['others'] = $draft['others'];
	$public['products'] = array();
	foreach ( $draft['products'] as $p ) {
		if ( $p['hidden'] ) continue;
		$public['products'][] = array_intersect_key( $p, array_flip( array( 'name','description','category','image','price','unit','available','stock' ) ) );
	}
	return $public;
}

/** Delete exactly the confirmed owner revision and its referenced, owned images.
 * The join makes cleanup part of the same statement as removing the menu so a
 * concurrent new menu cannot lose images between separate deletion queries.
 */
function sp_sm_delete( $body, $row, $uid, $conflict ) {
	global $wpdb;
	if ( true !== ( $body['confirm'] ?? false ) ) return sp_sm_error( 'حذف منو رو تأیید کن.' );
	if ( ! $row || ! is_string( $body['slug'] ?? null ) || $body['slug'] !== $row['slug'] )
		return $conflict;
	$revision = (int) $row['revision'];
	$menus = $wpdb->prefix.'sp_sales_menus';
	$images = $wpdb->prefix.'sp_sales_images';
	$tokens = array_unique( array_merge(
		sp_sm_tokens( json_decode( $row['draft'] ?? '[]', true ) ),
		sp_sm_tokens( json_decode( $row['snapshot'] ?? '[]', true ) )
	) );
	$tokens = array_values( array_filter( $tokens, function ( $token ) {
		return is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/D', $token );
	} ) );
	if ( $tokens ) {
		$placeholders = implode( ',', array_fill( 0, count( $tokens ), '%s' ) );
		$args = array_merge( $tokens, array( $uid, $revision, $row['slug'] ) );
		$result = $wpdb->query( $wpdb->prepare(
			"DELETE m,i FROM $menus AS m LEFT JOIN $images AS i ON i.owner=m.owner AND i.token IN ($placeholders)
			 WHERE m.owner=%d AND m.revision=%d AND m.slug=%s AND m.blocked=0",
			$args
		) );
	} else {
		$result = $wpdb->delete( $menus, array( 'owner'=>$uid, 'revision'=>$revision, 'slug'=>$row['slug'], 'blocked'=>0 ), array( '%d','%d','%s','%d' ) );
	}
	if ( false === $result ) return sp_sm_error( 'حذف منو انجام نشد. دوباره امتحان کن.', 500 );
	if ( $result < 1 ) return $conflict;
	return array( 'ok'=>true, 'deleted'=>true, 'revision'=>0 );
}

function sp_sm_save( $body, $row, $uid, $action ) {
	global $wpdb;
	$table = $wpdb->prefix . 'sp_sales_menus';
	$revision = (int) ( $row['revision'] ?? 0 );
	$conflict = sp_sm_error( 'نسخه تغییر کرده یا این لینک گرفته شده. لینک دیگری انتخاب کن یا صفحه رو تازه کن.', 409 );
	if ( $revision !== ( $body['revision'] ?? null ) ) return $conflict;
	if ( 'delete' === $action ) return sp_sm_delete( $body, $row, $uid, $conflict );
	$where = array( 'owner'=>$uid, 'revision'=>$revision, 'blocked'=>0 );
	$update = array( 'revision'=>$revision + 1 );
	$result = array( 'revision'=>$revision + 1 );
	$added = 0;
	if ( 'disable' === $action && $row ) {
		$update['active'] = 0;
		$update['indexable'] = 0;
	} elseif ( 'preview' === $action || ( 'publish' === $action && $row ) ) {
		$recipes = sp_sm_recipes( $uid );
		$previous = $row ? json_decode( $row['draft'], true ) : array();
		// Publish only the saved revision that was previewed.
		$d = sp_sm_clean( 'preview' === $action ? ( $body['draft'] ?? null ) : $previous, $row, $uid, $recipes );
		if ( is_wp_error( $d ) ) return $d;
		$public = sp_sm_snapshot( $d );
		if ( ! $public['products'] ) return sp_sm_error( 'حداقل یک محصول قابل نمایش اضافه کن.' );
		if ( 'preview' === $action ) {
			$update['draft'] = wp_json_encode( $d );
			$added = count( $d['products'] ) - count( $previous['products'] ?? array() );
			$result['draft'] = $d;
			ob_start();
			sp_sm_render( $public, true );
			$result['html'] = ob_get_clean();
		} else {
			$base = array();
			$before = json_decode( $row['baseline'] ?? '[]', true );
			foreach ( $d['products'] as $p ) {
				$id = $p['recipe'];
				if ( ! $id || $p['hidden'] ) continue;
				// Unrelated edits must not reset a cost increase warning.
				$base[ $id ] = array( 'price'=>$p['price'], 'unit'=>$p['unit'],
					'cost'=>( $before[ $id ]['price'] ?? null ) === $p['price'] && ( $before[ $id ]['unit'] ?? null ) === $p['unit'] ? ( $before[ $id ]['cost'] ?? null ) : ( $recipes[ $id ]['cost'] ?? null ) );
			}
			$update['baseline'] = wp_json_encode( $base );
			$update['snapshot'] = wp_json_encode( $public );
			$update['active'] = 1;
			$update['indexable'] = 0;
		}
	} else return sp_sm_error( 'درخواست معتبر نیست.' );
	if ( $row ) {
		if ( 1 !== $wpdb->update( $table, $update, $where ) ) return $conflict;
	} else {
		$update += array( 'owner'=>$uid, 'slug'=>$d['slug'], 'created'=>current_time( 'mysql' ) );
		$errors = $wpdb->suppress_errors();
		$ok = $wpdb->insert( $table, $update );
		$wpdb->suppress_errors( $errors );
		if ( ! $ok ) return $conflict;
		sp_sm_log( $uid, 'sales_menu_created' );
	}
	for ( $i=0; $i<$added; $i++ ) sp_sm_log( $uid, 'sales_menu_product_added' );
	if ( 'publish' === $action ) sp_sm_log( $uid, 'sales_menu_published' );
	return $result;
}

function sp_sm_owner_request( WP_REST_Request $request ) {
	global $wpdb;
	$uid = get_current_user_id();
	$row = sp_sm_row( $uid );
	if ( ! empty( $row['blocked'] ) ) return sp_sm_error( 'این منو توسط مدیریت متوقف شده.', 403 );
	if ( ! sp_sm_allow( 'owner'.$uid, 50 ) ) return sp_sm_error( 'یک دقیقه بعد دوباره امتحان کن.', 429 );
	if ( 'image' === $request['op'] ) return sp_sm_upload( $request, $uid );
	$body = $request->get_json_params();
	if ( 'feedback' === $request['op'] && $row ) {
		$rating = $body['rating'] ?? 0;
		if ( ! is_int( $rating ) || $rating < 1 || $rating > 5 ) return sp_sm_error( 'یک امتیاز انتخاب کن.' );
		$ok = $wpdb->update( $wpdb->prefix.'sp_sales_menus', array( 'rating'=>$rating, 'feedback'=>sp_sm_text( $body['feedback'] ?? '', 350 ) ), array( 'owner'=>$uid ) );
		return false === $ok ? sp_sm_error( 'ثبت نشد.' ) : array( 'ok'=>true );
	}
	if ( 'event' === $request['op'] ) {
		$type = $body['event'] ?? '';
		if ( ! in_array( $type, array( 'sales_menu_feature_viewed','sales_menu_creation_started','sales_menu_share_clicked','sales_menu_link_copied' ), true ) ) return sp_sm_error( 'رویداد نامعتبره.' );
		sp_sm_log( $uid, $type );
		return array( 'ok'=>true );
	}
	return sp_sm_save( $body, $row, $uid, $request['op'] );
}
add_action( 'rest_api_init', function () {
	register_rest_route( 'soodpaz/v1', '/sales-menu/(?P<op>preview|publish|disable|delete|feedback|image|event)', array(
		'methods'=>'POST', 'callback'=>'sp_sm_owner_request',
		'permission_callback'=>function ( $r ) {
			return is_user_logged_in() && sp_sm_enabled( get_current_user_id() ) && (bool) wp_verify_nonce( $r->get_header( 'X-WP-Nonce' ), 'wp_rest' );
		},
	) );
} );

add_action( 'delete_user', function ( $uid ) {
	global $wpdb;
	if ( '1' !== get_option( 'sp_sm_schema' ) ) return;
	foreach ( array( 'sp_sales_menus','sp_sales_images' ) as $name ) $wpdb->delete( $wpdb->prefix.$name, array( 'owner'=>$uid ) );
} );

function sp_sm_dashboard( $uid ) {
	$row = sp_sm_row( $uid );
	$recipes = sp_sm_recipes( $uid );
	$warnings = array();
	foreach ( json_decode( $row['baseline'] ?? '[]', true ) as $id=>$base ) {
		if ( empty( $row['active'] ) || ! isset( $recipes[ $id ] ) || $base['unit'] !== $recipes[ $id ]['unit'] ) continue;
		$r = &$recipes[ $id ];
		$r['live'] = $base['price'];
		$r['margin'] = sp_v1_margin( $r['live'], $r['cost'] );
		if ( $base['cost'] && $r['cost'] > $base['cost'] ) {
			$warnings[] = $r['name'];
			$r['warn'] = true;
		}
		unset( $r );
	}
	$published = json_decode( $row['snapshot'] ?? 'null', true );
	$state = array(
		'liveName'=>$published['name'] ?? '',
		'unpublished'=>$published && sp_sm_normalize_snapshot( $published ) !== sp_sm_normalize_snapshot( sp_sm_snapshot( json_decode( $row['draft'], true ) ) ),
		'draft'=>sp_sm_contact_draft( json_decode( $row['draft'] ?? 'null', true ) ), 'active'=>! empty( $row['active'] ),
		'revision'=>(int) ( $row['revision'] ?? 0 ), 'blocked'=>! empty( $row['blocked'] ),
		'themes'=>sp_sm_themes(), 'recipes'=>(object) $recipes, 'units'=>sp_sm_units(), 'limit'=>sp_sm_config()['limit'],
		'nonce'=>wp_create_nonce( 'wp_rest' ), 'api'=>rest_url( 'soodpaz/v1/sales-menu/' ),
		'root'=>sp_sm_url(), 'rating'=>(int) ( $row['rating'] ?? 0 ), 'feedback'=>$row['feedback'] ?? '',
	);
	return array( $state, $warnings );
}

add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_page( 'dashboard' ) || ! sp_sm_enabled( get_current_user_id() ) ) return;
	wp_enqueue_style( 'sp-sales', SP_URI.'/assets/css/sales-menu.css', array( 'sp-main' ), filemtime( SP_DIR.'/assets/css/sales-menu.css' ) );
	wp_enqueue_script( 'sp-sales', SP_URI.'/assets/js/sales-menu.js', array( 'sp-account' ), filemtime( SP_DIR.'/assets/js/sales-menu.js' ), true );
}, 35 );
