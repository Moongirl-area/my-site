<?php
/**
 * Soodpaz Phase 6A — Persian Food Product Variant Classification Engine.
 *
 * Pure, deterministic Persian NLP classification module that separates financially
 * distinct food ingredient variants (e.g. animal butter vs margarine, dairy vs non-dairy
 * pastry cream, dark vs milk/white & real vs compound chocolate, full-fat vs low-fat/Greek
 * dairy, Iranian vs imported/broken rice) prior to statistical price aggregation.
 *
 * Design principles:
 * - PHP 8.0+ and WordPress compatible.
 * - Pure deterministic transformation: no AI/LLM calls, no HTTP requests, no DB access,
 *   no WordPress hooks, and no mutation of input parameters.
 * - Persian/Arabic digit, character, diacritic, and half-space (ZWNJ) normalization.
 * - Pre-extraction and stripping of package weight/volume/count tokens so package sizes
 *   (e.g. "100 گرم", "1000 گرم") do not collide with cocoa percentage, fat percentage, or flour grade ("000").
 * - Brand phrase masking (e.g. "شیرین عسل") so brand tokens do not trigger false-positive flavor matches.
 * - Non-fabrication of missing attributes: unspecified attributes remain explicitly `'unknown'` or `null`.
 * - Contradiction detection across mutually exclusive attributes.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize Persian and Arabic characters, digits, half-spaces, and punctuation
 * into a canonical single-spaced UTF-8 string.
 *
 * @param string $text Raw Persian/Arabic/English text.
 * @return string Canonical normalized string.
 */
function sp_var_normalize_text( string $text ): string {
	if ( '' === $text ) {
		return '';
	}

	$mapped = strtr(
		$text,
		array(
			'۰'        => '0',
			'۱'        => '1',
			'۲'        => '2',
			'۳'        => '3',
			'۴'        => '4',
			'۵'        => '5',
			'۶'        => '6',
			'۷'        => '7',
			'۸'        => '8',
			'۹'        => '9',
			'٠'        => '0',
			'١'        => '1',
			'٢'        => '2',
			'٣'        => '3',
			'٤'        => '4',
			'٥'        => '5',
			'٦'        => '6',
			'٧'        => '7',
			'٨'        => '8',
			'٩'        => '9',
			'ي'        => 'ی',
			'ى'        => 'ی',
			'ئ'        => 'ی',
			'ك'        => 'ک',
			'ة'        => 'ه',
			'ۀ'        => 'ه',
			'ؤ'        => 'و',
			'إ'        => 'ا',
			'أ'        => 'ا',
			'ٱ'        => 'ا',
			'٪'        => '%',
			'٫'        => '.',
			'٬'        => ',',
			'،'        => ' ',
			'؛'        => ' ',
			"\u{200c}" => ' ', // Persian half-space (ZWNJ)
			"\u{200d}" => '',
			"\u{200e}" => '',
			"\u{200f}" => '',
			"\u{feff}" => '',
			"\u{0640}" => '',  // Arabic tatweel
		)
	);

	// Remove Arabic harakat / diacritics.
	$mapped = (string) preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $mapped );

	// Normalize percentage spacing and brackets while preserving decimal numbers.
	$mapped = (string) preg_replace( '/(\d)\s*%/u', '$1%', $mapped );
	$mapped = (string) preg_replace( '/[()\[\]{}"\'«»]/u', ' ', $mapped );
	$mapped = (string) preg_replace( '/\s+/u', ' ', $mapped );

	return trim( $mapped );
}

/**
 * Extract package weight, volume, and count mentions from a normalized product title
 * and return both the extracted size tokens and a size-stripped attribute-scanning string.
 *
 * Stripping package measurements prevents numbers like "100 گرم", "85 گرم", or "1000 گرم"
 * from colliding with cocoa percentages ("85%"), fat percentages, or flour grades ("000").
 *
 * @param string $norm_title Normalized product title.
 * @return array{clean_text:string, package_tokens:array<int,string>}
 */
function sp_var_separate_package_size( string $norm_title ): array {
	$tokens  = array();
	$working = $norm_title;

	$patterns = array(
		// Multipack expressions: "بسته 12 عددی", "شانه 30 تایی", "پک 4 عددی"
		'~(?<![\p{L}\d.])(?:(?:بسته|پک|شانه|کارتن|جعبه)(?:\s+ی)?\s+)?\d+(?:\.\d+)?\s*(?:عددی|عدد|تایی|تا|برگی|برگ|قالب|شاخه|حلقه|pcs?)(?![\p{L}\d])~iu',
		// Explicit weight/volume labels with numbers or Persian fractions: "وزن 1800 گرم", "1.5 لیتری", "100 گرمی", "نیم کیلو"
		'~(?<![\p{L}\d.])(?:(?:وزن|حجم)(?:\s+خالص)?\s+)?(?:\d+(?:,\d{3})*(?:\.\d+)?|یک|نیم|ربع)\s*(?:کیلو\s*گرم|کیلو|گرم|میلی\s*لیتر|لیتر|سی\s*سی|مثقال|میل|kg|gr|gm|g|ml|cc|lit|ltr|l)(?:یی|ی)?(?![\p{L}\d%])~iu',
	);

	foreach ( $patterns as $pattern ) {
		if ( preg_match_all( $pattern, $working, $matches ) ) {
			foreach ( $matches[0] as $hit ) {
				$tokens[] = trim( $hit );
			}
			$working = (string) preg_replace( $pattern, ' ', $working );
		}
	}

	$working = trim( (string) preg_replace( '/\s+/u', ' ', $working ) );

	return array(
		'clean_text'     => $working,
		'package_tokens' => $tokens,
	);
}

/**
 * Mask multi-word Iranian brand names whose tokens overlap with flavor or attribute words
 * (e.g. "شیرین عسل", "عسل بانو", "گندم طلایی") so brand names do not trigger substring false positives.
 *
 * @param string              $text     Size-stripped normalized text.
 * @param array<string,mixed> $metadata Optional metadata (may contain explicit brand_name).
 * @return string Text safe for flavor/attribute lexical matching.
 */
function sp_var_mask_confusable_brands( string $text, array $metadata = array() ): string {
	$masked = $text;

	$confusable_brands = array(
		'شیرین عسل',
		'عسل بانو',
		'گندم طلایی',
		'خوشه طلایی',
		'توت فرنگی طلایی',
	);

	if ( ! empty( $metadata['brand_name'] ) && is_string( $metadata['brand_name'] ) ) {
		$norm_brand = sp_var_normalize_text( $metadata['brand_name'] );
		if ( '' !== $norm_brand && strpos( $norm_brand, ' ' ) !== false ) {
			array_unshift( $confusable_brands, $norm_brand );
		}
	}

	foreach ( array_unique( $confusable_brands ) as $brand_phrase ) {
		$quoted = preg_quote( $brand_phrase, '~' );
		// Mask the brand phrase only when it follows the leading product noun.
		$masked = (string) preg_replace( '~(?<=\s)' . $quoted . '(?![\p{L}])~iu', ' __BRAND__ ', $masked );
	}

	return trim( (string) preg_replace( '/\s+/u', ' ', $masked ) );
}

/**
 * Match a lexical pattern with strict Persian/Latin word boundaries and append evidence when matched.
 *
 * @param string                         $text      Normalized target text.
 * @param string                         $regex_alt Alternation body (without outer delimiters).
 * @param string                         $attribute Attribute name for evidence logging.
 * @param mixed                          $value     Attribute value associated with match.
 * @param array<int,array<string,mixed>> $evidence  Reference to matched_evidence list.
 * @param string                         $source    Evidence source ('title' or 'metadata').
 * @return bool True if matched.
 */
function sp_var_match(
	string $text,
	string $regex_alt,
	string $attribute,
	$value,
	array &$evidence,
	string $source = 'title'
): bool {
	if ( '' === $text ) {
		return false;
	}
	$pattern = '~(?<![\p{L}\d])(?:' . $regex_alt . ')(?![\p{L}\d])~iu';
	if ( preg_match( $pattern, $text, $m ) ) {
		$evidence[] = array(
			'attribute' => $attribute,
			'value'     => $value,
			'token'     => trim( $m[0] ),
			'source'    => $source,
		);
		return true;
	}
	return false;
}

/**
 * Collect all percentage claims before deciding. Never pick one conflicting
 * percentage based on whether it came first, or came from a feed.
 */
function sp_var_percentage( string $field, string $text, array $metadata, array &$evidence ) {
	$cocoa = 'cocoa_percent' === $field;
	$claims = array();
	$invalid = false;
	if ( isset( $metadata[ $field ] ) ) {
		$raw = $metadata[ $field ];
		$token = is_string( $raw ) || is_int( $raw ) || is_float( $raw ) ? sp_var_normalize_text( (string) $raw ) : '';
		if ( preg_match( '~^([0-9]+(?:\.[0-9]+)?)\s*(?:%|درصد)?$~uD', $token, $m ) ) {
			$claims[] = array( $m[1], $token, 'metadata' );
		} else {
			$invalid = true;
		}
	}
	$ignore = 'تخفیف|ارزان\s*تر|رایگان|پروتیین|پروتئین|اضافه|بیشتر|کمتر|discount|off';
	$ignore .= $cocoa ? '|چربی' : '|کاکایو|تلخ';
	preg_match_all( '~(?<![\d.])(\d+(?:\.\d+)?)\s*(?:%|درصد)~u', $text, $matches, PREG_OFFSET_CAPTURE );
	foreach ( $matches[0] as $i => $match ) {
		list( $token, $offset ) = $match;
		$left = substr( $text, 0, $offset );
		$right = substr( $text, $offset + strlen( $token ) );
		if ( preg_match( '~^\s*(?:قند|شکر)~u', $right ) || preg_match( '~(?:' . $ignore . ')\s*:?\s*$~iu', $left ) || preg_match( '~^\s*(?:' . $ignore . ')~iu', $right ) ) {
			continue;
		}
		if ( preg_match( '~\d\s*(?:و|تا|الی|/|,|–|-)\s*$~u', $left ) ) {
			$invalid = true;
			continue;
		}
		$claims[] = array( $matches[1][ $i ][0], $token, 'title' );
	}
	$values = array();
	foreach ( $claims as list( $number, $token, $source ) ) {
		$value = (float) $number;
		if ( ! is_finite( $value ) || $value > 100 || ( $cocoa && $value <= 0 ) ) {
			$invalid = true;
			continue;
		}
		if ( $cocoa && floor( $value ) === $value ) {
			$value = (int) $value;
		}
		$values[ (string) $value ] = $value;
		$evidence[] = array( 'attribute' => $field, 'value' => $value, 'token' => $token, 'source' => $source );
	}
	if ( $invalid || count( $values ) > 1 ) {
		$evidence[] = array( 'attribute' => 'percentage_conflict', 'value' => $field, 'token' => '', 'source' => 'validation' );
		return null;
	}
	return $values ? reset( $values ) : null;
}

function sp_var_extract_fat_percent( string $text, array $metadata, array &$evidence ): ?float {
	return sp_var_percentage( 'fat_percent', $text, $metadata, $evidence );
}

function sp_var_extract_cocoa_percent( string $text, array $metadata, array &$evidence ) {
	return sp_var_percentage( 'cocoa_percent', $text, $metadata, $evidence );
}

/**
 * Resolve normalized metadata string helper.
 *
 * @param array<string,mixed> $metadata Metadata array.
 * @param array<int,string>   $keys     Candidate keys to inspect.
 * @return string Combined normalized metadata text.
 */
function sp_var_metadata_text( array $metadata, array $keys = array( 'type' ) ): string {
	$parts = array();
	foreach ( $keys as $k ) {
		if ( ! isset( $metadata[ $k ] ) ) {
			continue;
		}
		if ( is_string( $metadata[ $k ] ) && '' !== trim( $metadata[ $k ] ) ) {
			$parts[] = sp_var_normalize_text( $metadata[ $k ] );
		} elseif ( is_array( $metadata[ $k ] ) ) {
			foreach ( $metadata[ $k ] as $sub ) {
				if ( is_string( $sub ) && '' !== trim( $sub ) ) {
					$parts[] = sp_var_normalize_text( $sub );
				}
			}
		}
	}
	return implode( ' ', $parts );
}

/**
 * Build standardized return payload for `sp_classify_ingredient_variant()`.
 *
 * @param string                         $ingredient_key    Original ingredient key.
 * @param string                         $variant_id        Deterministic variant identifier.
 * @param string                         $variant_name_fa   Persian human-readable variant label.
 * @param array<string,mixed>            $attributes        Independent structured attributes.
 * @param string                         $confidence        'high'|'medium'|'low'.
 * @param bool                           $needs_review      Whether human/admin review is needed.
 * @param array<int,string>              $exclusion_reasons Stable English exclusion reason codes.
 * @param array<int,array<string,mixed>> $matched_evidence  Extracted lexical/metadata evidence.
 * @return array<string,mixed>
 */
function sp_var_result(
	string $ingredient_key,
	string $variant_id,
	string $variant_name_fa,
	array $attributes,
	string $confidence,
	bool $needs_review,
	array $exclusion_reasons,
	array $matched_evidence
): array {
	return array(
		'ingredient_key'    => $ingredient_key,
		'variant_id'        => $variant_id,
		'variant_name_fa'   => $variant_name_fa,
		'attributes'        => $attributes,
		'confidence'        => $confidence,
		'needs_review'      => $needs_review,
		'exclusion_reasons' => array_values( array_unique( $exclusion_reasons ) ),
		'matched_evidence'  => array_values( $matched_evidence ),
	);
}

/* ==========================================================================
 * GROUP 1: MILK ('milk')
 * ========================================================================== */

/**
 * Classify milk variants (full fat, low fat, semi-skimmed, skimmed, flavored, lactose-free).
 *
 * @param string              $ingredient_key Target key ('milk').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_milk( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence   = array();
	$exclusions = array();
	$combined   = trim( $clean_text . ' ' . $meta_text );

	// Guard non-liquid-milk or non-dairy / non-cow products first.
	$is_condensed = sp_var_match( $clean_text, 'شیر\s+عسلی|تغلیظ\s+شده', 'product_form', 'condensed', $evidence );
	$is_powder    = sp_var_match( $clean_text, 'شیر\s+خشک|پودر\s+شیر', 'product_form', 'powder', $evidence );

	$plant_source = null;
	$plant_map    = array(
		'almond'   => 'شیر\s+بادام',
		'soy'      => 'شیر\s+سویا',
		'coconut'  => 'شیر\s+نارگیل',
		'oat'      => 'شیر\s+جو(?:\s+دوسر)?',
		'hazelnut' => 'شیر\s+فندق',
	);
	foreach ( $plant_map as $p_key => $p_re ) {
		if ( sp_var_match( $clean_text, $p_re, 'milk_source', $p_key, $evidence ) ) {
			$plant_source = $p_key;
			break;
		}
	}

	$non_cow = null;
	foreach ( array( 'goat' => 'شیر\s+بز', 'camel' => 'شیر\s+شتر', 'sheep' => 'شیر\s+گوسفند(?:ی)?', 'buffalo' => 'شیر\s+گاومیش' ) as $nc_k => $nc_re ) {
		if ( sp_var_match( $clean_text, $nc_re, 'milk_source', $nc_k, $evidence ) ) {
			$non_cow = $nc_k;
			break;
		}
	}

	// Fat level detection (keep each claim distinct to detect contradictions).
	$fat_claims = array();
	if ( sp_var_match( $combined, 'پر\s*چرب|چربی\s+کامل|شیر\s+کامل', 'fat_level', 'full_fat', $evidence ) ) {
		$fat_claims[] = 'full_fat';
	}
	if ( sp_var_match( $combined, 'کم\s*چرب', 'fat_level', 'low_fat', $evidence ) ) {
		$fat_claims[] = 'low_fat';
	}
	if ( sp_var_match( $combined, 'نیم\s*چرب|نیمه\s*چرب', 'fat_level', 'semi_skimmed', $evidence ) ) {
		$fat_claims[] = 'semi_skimmed';
	}
	if ( sp_var_match( $combined, 'بدون\s+چربی|فاقد\s+چربی|پس\s*چرخ|زیرو|چربی\s+صفر', 'fat_level', 'skimmed', $evidence ) ) {
		$fat_claims[] = 'skimmed';
	}

	$fat_percent = sp_var_extract_fat_percent( $clean_text, $metadata, $evidence );

	// Check numeric vs qualitative fat contradictions without inferring fat_percent when missing.
	$contradictions = array();
	if ( count( $fat_claims ) > 1 ) {
		$contradictions[] = 'conflicting_fat_level_labels';
	}
	if ( null !== $fat_percent && 1 === count( $fat_claims ) ) {
		$claim = $fat_claims[0];
		if ( 'skimmed' === $claim && $fat_percent > 0.5 ) {
			$contradictions[] = 'skimmed_with_high_fat_percent';
		} elseif ( 'full_fat' === $claim && $fat_percent < 2.5 ) {
			$contradictions[] = 'full_fat_with_low_fat_percent';
		} elseif ( 'low_fat' === $claim && $fat_percent >= 2.8 ) {
			$contradictions[] = 'low_fat_with_high_fat_percent';
		}
	}

	$fat_level = 1 === count( $fat_claims ) ? $fat_claims[0] : ( count( $fat_claims ) > 1 ? 'contradictory' : 'unknown' );

	// Lactose status.
	$lactose_free = sp_var_match( $combined, 'بدون\s+لاکتوز|فاقد\s+لاکتوز|لاکتوز\s+فری', 'lactose_free', true, $evidence );

	// Flavor detection (safe against "شیر عسلی" condensed milk and masked brand names).
	$flavor      = 'unknown';
	$is_flavored = false;
	if ( ! $is_condensed ) {
		$flavor_patterns = array(
			'cocoa'      => 'کاکائو(?:یی)?|کاکایو(?:یی)?',
			'chocolate'  => 'شکلات(?:ی)?',
			'banana'     => 'موز(?:ی)?',
			'strawberry' => 'توت\s*فرنگی',
			'coffee'     => 'قهوه|نسکافه|کاپوچینو|اسپرسو',
			'honey'      => 'شیر\s+عسل|طعم\s+عسل|با\s+عسل|عسل(?:ی)?',
			'vanilla'    => 'وانیل(?:ی)?',
			'pistachio'  => 'پسته(?:\s*ای)?',
			'date'       => 'خرما(?:یی)?',
			'caramel'    => 'کارامل(?:ی)?',
			'mango'      => 'انبه',
			'fruity'     => 'میوه(?:\s*ای)?|طعم\s*دار',
		);
		foreach ( $flavor_patterns as $fl_key => $fl_re ) {
			if ( sp_var_match( $clean_text, $fl_re, 'flavor', $fl_key, $evidence ) ) {
				$flavor      = $fl_key;
				$is_flavored = true;
				break;
			}
		}
	}

	$explicit_plain = sp_var_match( $clean_text, 'ساده', 'flavor', 'plain', $evidence );
	if ( $explicit_plain && $is_flavored ) {
		$contradictions[] = 'plain_and_flavored_conflict';
	} elseif ( $explicit_plain ) {
		$flavor = 'plain';
	}

	// Processing / shelf-life type (independent attribute).
	$processing = 'unknown';
	$is_uht     = sp_var_match( $combined, 'استریل(?:یزه)?|مدت\s*دار|فرادما|uht', 'processing', 'uht_sterilized', $evidence );
	$is_past    = sp_var_match( $combined, 'پاستوریزه|تازه', 'processing', 'pasteurized', $evidence );
	if ( $is_uht && ! $is_past ) {
		$processing = 'uht_sterilized';
	} elseif ( $is_past && ! $is_uht ) {
		$processing = 'pasteurized';
	} elseif ( $is_uht && $is_past ) {
		$processing = 'pasteurized_and_uht_claimed';
	}

	$attributes = array(
		'fat_level'    => $fat_level,
		'fat_percent'  => $fat_percent,
		'flavored'     => $is_flavored,
		'flavor'       => $flavor,
		'lactose_free' => $lactose_free,
		'milk_source'  => $plant_source ?? ( $non_cow ?? 'unknown' ),
		'product_form' => $is_condensed ? 'condensed' : ( $is_powder ? 'powder' : 'liquid' ),
		'processing'   => $processing,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'milk_contradictory', 'شیر با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	if ( $is_condensed || $is_powder ) {
		$exclusions[] = $is_condensed ? 'condensed_milk_excluded' : 'powdered_milk_excluded';
		return sp_var_result(
			$ingredient_key,
			$is_condensed ? 'milk_condensed' : 'milk_powder',
			$is_condensed ? 'شیر عسلی تغلیظ‌شده' : 'شیر خشک',
			$attributes,
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	if ( null !== $plant_source ) {
		$exclusions[] = 'plant_based_milk_excluded';
		return sp_var_result( $ingredient_key, 'milk_plant_based', 'شیر گیاهی', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( null !== $non_cow ) {
		$exclusions[] = 'non_bovine_milk_excluded';
		return sp_var_result( $ingredient_key, 'milk_non_cow', 'شیر غیرگاوی', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_flavored ) {
		$exclusions[] = 'flavored_milk_excluded';
		return sp_var_result( $ingredient_key, 'milk_flavored', 'شیر طعم‌دار', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $lactose_free ) {
		$exclusions[] = 'lactose_free_milk_excluded';
		return sp_var_result( $ingredient_key, 'milk_lactose_free', 'شیر بدون لاکتوز', $attributes, 'high', false, $exclusions, $evidence );
	}

	$fat_variants = array(
		'full_fat'     => array( 'milk_full_fat', 'شیر پرچرب' ),
		'low_fat'      => array( 'milk_low_fat', 'شیر کم‌چرب' ),
		'semi_skimmed' => array( 'milk_semi_skimmed', 'شیر نیم‌چرب' ),
		'skimmed'      => array( 'milk_skimmed', 'شیر بدون چربی' ),
	);

	if ( isset( $fat_variants[ $fat_level ] ) ) {
		return sp_var_result(
			$ingredient_key,
			$fat_variants[ $fat_level ][0],
			$fat_variants[ $fat_level ][1],
			$attributes,
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	return sp_var_result(
		$ingredient_key,
		'milk_unspecified',
		'شیر ساده (درصد چربی نامشخص)',
		$attributes,
		'medium',
		true,
		$exclusions,
		$evidence
	);
}

/* ==========================================================================
 * GROUP 2: BUTTER ('butter', 'margarine')
 * ========================================================================== */

/**
 * Classify butter variants (animal butter, margarine, salted, unsalted, reduced fat).
 *
 * @param string              $ingredient_key Target key ('butter' or 'margarine').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_butter( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	// Guard nut, seed, and cocoa butters.
	if ( sp_var_match( $clean_text, 'کره\s+(?:بادام(?:\s+زمینی)?|پسته|فندق|گردو|کنجد|نارگیل|کاکائو|کاکایو)|ارده', 'origin', 'nut_or_cocoa', $evidence ) ) {
		$exclusions[] = 'nut_or_cocoa_butter_excluded';
		return sp_var_result(
			$ingredient_key,
			'butter_nut_or_cocoa',
			'کره مغزیجات یا کاکائو',
			array(
				'origin'        => 'nut_or_cocoa',
				'salt_level'    => 'unknown',
				'fat_reduction' => 'unknown',
				'fat_percent'   => null,
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	$is_animal = sp_var_match( $combined, 'حیوانی|گاوی|گوسفندی|پاستوریزه\s+حیوانی|کره\s+سنتی\s+دوغی|دوغی', 'origin', 'animal', $evidence );
	$is_plant  = sp_var_match( $combined, 'گیاهی|مارگارین|نباتی', 'origin', 'margarine', $evidence );

	if ( $is_animal && $is_plant ) {
		$contradictions[] = 'animal_and_margarine_conflict';
	}

	$origin = $is_animal && ! $is_plant ? 'animal' : ( $is_plant && ! $is_animal ? 'margarine' : ( $is_animal && $is_plant ? 'contradictory' : 'unknown' ) );

	// Salted vs unsalted (match unsalted before salted so "بدون نمک" does not falsely trigger "نمک").
	$is_unsalted = sp_var_match( $combined, 'بدون\s+نمک|بی\s*نمک|فاقد\s+نمک', 'salt_level', 'unsalted', $evidence );
	$without_neg = (string) preg_replace( '~(?:بدون|بی|فاقد)\s*نمک~iu', ' ', $combined );
	$is_salted   = sp_var_match( $without_neg, 'نمکی|شور|با\s+نمک|نمک\s*دار', 'salt_level', 'salted', $evidence );

	if ( $is_salted && $is_unsalted ) {
		$contradictions[] = 'salted_and_unsalted_conflict';
	}
	$salt_level = $is_salted && ! $is_unsalted ? 'salted' : ( $is_unsalted && ! $is_salted ? 'unsalted' : 'unknown' );

	// Reduced fat vs standard fat.
	$is_reduced_fat = sp_var_match( $combined, 'کم\s*چرب|چربی\s+کاهش\s+یافته|لایت|رژیمی', 'fat_reduction', 'reduced_fat', $evidence );
	$is_full_fat    = sp_var_match( $combined, 'پر\s*چرب', 'fat_reduction', 'full_fat', $evidence );
	if ( $is_reduced_fat && $is_full_fat ) {
		$contradictions[] = 'reduced_and_full_fat_conflict';
	}
	$fat_percent   = sp_var_extract_fat_percent( $clean_text, $metadata, $evidence );
	$fat_reduction = $is_reduced_fat ? 'reduced_fat' : ( $is_full_fat ? 'full_fat' : 'unknown' );

	// Flavored butter guard (e.g. garlic/herb butter).
	$is_flavored = sp_var_match( $clean_text, 'سیر|سبزیجات|طعم\s*دار|زعفرانی', 'flavored', true, $evidence );
	if ( $is_flavored ) {
		$exclusions[] = 'flavored_butter_excluded';
	}

	$attributes = array(
		'origin'        => $origin,
		'salt_level'    => $salt_level,
		'fat_reduction' => $fat_reduction,
		'fat_percent'   => $fat_percent,
		'flavored'      => $is_flavored,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'butter_contradictory', 'کره با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	// Enforce ingredient_key compatibility ('butter' = animal butter; 'margarine' = plant margarine).
	if ( 'butter' === $ingredient_key && 'margarine' === $origin ) {
		$exclusions[] = 'margarine_excluded_for_animal_butter';
	} elseif ( 'margarine' === $ingredient_key && 'animal' === $origin ) {
		$exclusions[] = 'animal_butter_excluded_for_margarine';
	}

	if ( 'margarine' === $origin ) {
		if ( 'reduced_fat' === $fat_reduction ) {
			return sp_var_result( $ingredient_key, 'butter_margarine_reduced_fat', 'کره گیاهی کم‌چرب (مارگارین)', $attributes, 'high', false, $exclusions, $evidence );
		}
		if ( 'salted' === $salt_level ) {
			return sp_var_result( $ingredient_key, 'butter_margarine_salted', 'کره گیاهی نمکی (مارگارین)', $attributes, 'high', false, $exclusions, $evidence );
		}
		if ( 'unsalted' === $salt_level ) {
			return sp_var_result( $ingredient_key, 'butter_margarine_unsalted', 'کره گیاهی بدون نمک (مارگارین)', $attributes, 'high', false, $exclusions, $evidence );
		}
		return sp_var_result( $ingredient_key, 'butter_margarine', 'کره گیاهی (مارگارین)', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'animal' === $origin ) {
		if ( 'reduced_fat' === $fat_reduction ) {
			$exclusions[] = 'reduced_fat_butter_financially_distinct';
			return sp_var_result( $ingredient_key, 'butter_animal_reduced_fat', 'کره حیوانی کم‌چرب', $attributes, 'high', false, $exclusions, $evidence );
		}
		if ( 'salted' === $salt_level ) {
			return sp_var_result( $ingredient_key, 'butter_animal_salted', 'کره حیوانی نمکی', $attributes, 'high', false, $exclusions, $evidence );
		}
		if ( 'unsalted' === $salt_level ) {
			return sp_var_result( $ingredient_key, 'butter_animal_unsalted', 'کره حیوانی بدون نمک', $attributes, 'high', false, $exclusions, $evidence );
		}
		return sp_var_result( $ingredient_key, 'butter_animal', 'کره حیوانی', $attributes, 'high', false, $exclusions, $evidence );
	}

	// Origin unspecified (e.g. bare "کره پاستوریزه ۱۰۰ گرم"): keep origin = 'unknown' and flag for review.
	return sp_var_result(
		$ingredient_key,
		'butter_unspecified',
		'کره (منشأ حیوانی/گیاهی نامشخص)',
		$attributes,
		'low',
		true,
		$exclusions,
		$evidence
	);
}

/* ==========================================================================
 * GROUP 3: CREAM ('cream', 'freshcream')
 * ========================================================================== */

/**
 * Classify cream variants (pastry whipping cream, breakfast cream, dairy whipping cream, non-dairy whipping cream).
 *
 * @param string              $ingredient_key Target key ('cream' or 'freshcream').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_cream( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	if ( sp_var_match( $clean_text, 'پودر\s+خامه|خامه\s+اسپری|اسپری\s+خامه', 'physical_form', 'spray_or_powder', $evidence ) ) {
		$exclusions[] = 'spray_or_powder_cream_excluded';
		return sp_var_result(
			$ingredient_key,
			'cream_spray_or_powder',
			'اسپری یا پودر خامه',
			array(
				'usage_type'   => 'unknown',
				'dairy_source' => 'unknown',
				'whipping'     => 'unknown',
				'sweetened'    => 'unknown',
				'fat_percent'  => null,
				'flavor'       => 'unknown',
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	$is_pastry    = sp_var_match( $combined, 'قنادی|مخصوص\s+قنادی|کیک\s*پزی|تزیین\s+کیک', 'usage_type', 'pastry', $evidence );
	$is_breakfast = sp_var_match( $combined, 'صبحانه', 'usage_type', 'breakfast', $evidence );
	$is_whipping  = sp_var_match( $combined, 'فرم\s*گیر|ویپینگ|مینارین|فرم\s+گرفته|مخصوص\s+فرم', 'whipping', true, $evidence );

	if ( $is_pastry && $is_breakfast ) {
		$contradictions[] = 'pastry_and_breakfast_cream_conflict';
	}

	$is_non_dairy = sp_var_match( $combined, 'گیاهی|غیر\s*لبنی|مینارین|چربی\s+گیاهی|نباتی', 'dairy_source', 'non_dairy', $evidence );
	$is_dairy     = sp_var_match( $combined, '(?<!غیر )لبنی|حیوانی|خامه\s+تازه\s+گاوی|شیر\s+تازه', 'dairy_source', 'dairy', $evidence );

	if ( $is_non_dairy && $is_dairy ) {
		$contradictions[] = 'dairy_and_non_dairy_cream_conflict';
	}

	$dairy_source = $is_non_dairy && ! $is_dairy ? 'non_dairy' : ( $is_dairy && ! $is_non_dairy ? 'dairy' : ( $is_dairy && $is_non_dairy ? 'contradictory' : 'unknown' ) );

	$is_sweetened   = sp_var_match( $combined, 'شیرین\s+شده|شکردار|با\s+شکر', 'sweetened', 'sweetened', $evidence );
	$is_unsweetened = sp_var_match( $combined, 'بدون\s+شکر|فاقد\s+شکر|غیر\s*شیرین|کم\s*شیرین', 'sweetened', 'unsweetened', $evidence );
	if ( $is_sweetened && $is_unsweetened ) {
		$contradictions[] = 'sweetened_and_unsweetened_conflict';
	}
	$sweetened = $is_sweetened ? 'sweetened' : ( $is_unsweetened ? 'unsweetened' : 'unknown' );

	// Flavored breakfast cream detection (e.g. honey, chocolate, strawberry).
	$flavor      = 'unknown';
	$is_flavored = false;
	foreach ( array( 'honey' => 'عسل(?:ی)?', 'chocolate' => 'شکلات(?:ی)?|کاکائو(?:یی)?', 'strawberry' => 'توت\s*فرنگی', 'date' => 'خرما(?:یی)?' ) as $fl_k => $fl_re ) {
		if ( sp_var_match( $clean_text, $fl_re, 'flavor', $fl_k, $evidence ) ) {
			$flavor      = $fl_k;
			$is_flavored = true;
			break;
		}
	}
	if ( ! $is_flavored && sp_var_match( $clean_text, 'ساده', 'flavor', 'plain', $evidence ) ) {
		$flavor = 'plain';
	}

	$fat_percent = sp_var_extract_fat_percent( $clean_text, $metadata, $evidence );

	$usage_type = $is_pastry ? 'pastry' : ( $is_breakfast ? 'breakfast' : ( $is_whipping ? 'whipping' : 'unknown' ) );

	$attributes = array(
		'usage_type'   => $usage_type,
		'dairy_source' => $dairy_source,
		'whipping'     => $is_whipping || $is_pastry ? true : 'unknown',
		'sweetened'    => $sweetened,
		'fat_percent'  => $fat_percent,
		'flavored'     => $is_flavored,
		'flavor'       => $flavor,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'cream_contradictory', 'خامه با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	if ( $is_flavored ) {
		$exclusions[] = 'flavored_cream_excluded';
	}

	// Cross-key exclusions ('cream' = pastry whipping cream; 'freshcream' = plain breakfast cream).
	if ( 'cream' === $ingredient_key && 'breakfast' === $usage_type ) {
		$exclusions[] = 'breakfast_cream_excluded_for_pastry_cream';
	} elseif ( 'freshcream' === $ingredient_key && ( 'pastry' === $usage_type || $is_whipping || 'non_dairy' === $dairy_source ) ) {
		$exclusions[] = 'pastry_or_whipping_cream_excluded_for_breakfast_cream';
	}

	if ( 'breakfast' === $usage_type ) {
		if ( $is_flavored ) {
			return sp_var_result( $ingredient_key, 'cream_breakfast_flavored', 'خامه صبحانه طعم‌دار', $attributes, 'high', false, $exclusions, $evidence );
		}
		return sp_var_result( $ingredient_key, 'cream_breakfast', 'خامه صبحانه', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'pastry' === $usage_type ) {
		if ( 'non_dairy' === $dairy_source ) {
			return sp_var_result( $ingredient_key, 'cream_pastry_non_dairy', 'خامه قنادی غیرلبنی (گیاهی)', $attributes, 'high', false, $exclusions, $evidence );
		}
		if ( 'dairy' === $dairy_source ) {
			return sp_var_result( $ingredient_key, 'cream_pastry_dairy', 'خامه قنادی لبنی', $attributes, 'high', false, $exclusions, $evidence );
		}
		return sp_var_result( $ingredient_key, 'cream_pastry_whipping', 'خامه قنادی فرم‌گیر', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_whipping || 'non_dairy' === $dairy_source || 'dairy' === $dairy_source ) {
		if ( 'non_dairy' === $dairy_source ) {
			return sp_var_result( $ingredient_key, 'cream_non_dairy_whipping', 'خامه فرم‌گیر غیرلبنی (گیاهی)', $attributes, 'high', false, $exclusions, $evidence );
		}
		if ( 'dairy' === $dairy_source && $is_whipping ) {
			return sp_var_result( $ingredient_key, 'cream_dairy_whipping', 'خامه فرم‌گیر لبنی', $attributes, 'high', false, $exclusions, $evidence );
		}
	}

	// Plain pasteurized cream without explicit "صبحانه" or "قنادی".
	if ( 'freshcream' === $ingredient_key && sp_var_match( $combined, 'پاستوریزه|ساده', 'usage_hint', 'plain_pasteurized', $evidence ) ) {
		return sp_var_result( $ingredient_key, 'cream_breakfast', 'خامه صبحانه پاستوریزه', $attributes, 'medium', false, $exclusions, $evidence );
	}

	return sp_var_result( $ingredient_key, 'cream_unspecified', 'خامه (نوع کاربرد نامشخص)', $attributes, 'low', true, $exclusions, $evidence );
}

/* ==========================================================================
 * GROUP 4: CHOCOLATE ('chocolate', 'whitechoc')
 * ========================================================================== */

/**
 * Classify chocolate variants (dark/milk/white, cocoa percentage, compound vs real, baking vs confectionery).
 *
 * @param string              $ingredient_key Target key ('chocolate' or 'whitechoc').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_chocolate( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	// Guard spreads, syrups, and hot-chocolate beverages.
	if ( sp_var_match( $clean_text, 'شکلات\s+صبحانه|کرم\s+شکلات|سس\s+شکلات|هات\s+چاکلت|شکلات\s+داغ', 'application', 'spread_or_beverage', $evidence ) ) {
		$exclusions[] = 'chocolate_spread_or_beverage_excluded';
		return sp_var_result(
			$ingredient_key,
			'chocolate_spread_or_syrup',
			'شکلات صبحانه یا سس شکلات',
			array(
				'chocolate_type' => 'unknown',
				'cocoa_percent'  => null,
				'formulation'    => 'unknown',
				'application'    => 'spread_or_beverage',
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	// 1. Chocolate type: dark, milk, white.
	$types = array();
	if ( sp_var_match( $combined, 'تلخ|دارک|dark', 'chocolate_type', 'dark', $evidence ) ) {
		$types[] = 'dark';
	}
	if ( sp_var_match( $combined, 'شیری|milk', 'chocolate_type', 'milk', $evidence ) ) {
		$types[] = 'milk';
	}
	if ( sp_var_match( $combined, 'سفید|وایت|white', 'chocolate_type', 'white', $evidence ) ) {
		$types[] = 'white';
	}

	if ( count( $types ) > 1 ) {
		$contradictions[] = 'multiple_chocolate_types_claimed';
	}
	$chocolate_type = 1 === count( $types ) ? $types[0] : ( count( $types ) > 1 ? 'contradictory' : 'unknown' );

	// 2. Explicit cocoa percentage (not confused with package weight).
	$cocoa_percent = sp_var_extract_cocoa_percent( $clean_text, $metadata, $evidence );
	if ( null !== $cocoa_percent && 'white' === $chocolate_type && $cocoa_percent >= 45 ) {
		$contradictions[] = 'white_chocolate_with_high_dark_cocoa_percent';
	}

	// 3. Compound vs real chocolate (keeps 'unknown' when unspecified).
	$is_compound = sp_var_match( $combined, 'کامپاند|روکش\s+شکلات|فرآورده\s+کاکائویی|جانشین\s+کره\s+کاکائو|compound', 'formulation', 'compound', $evidence );
	$is_real     = sp_var_match( $combined, 'کوورتور|کوورچور|couverture|کره\s+کاکائو\s+خالص|شکلات\s+واقعی|شکلات\s+خالص', 'formulation', 'real', $evidence );
	if ( $is_compound && $is_real ) {
		$contradictions[] = 'compound_and_real_chocolate_conflict';
	}
	$formulation = $is_compound && ! $is_real ? 'compound' : ( $is_real && ! $is_compound ? 'real' : 'unknown' );

	// 4. Baking vs confectionery application & physical form.
	$is_baking        = sp_var_match( $combined, 'تخته\s*ای|سکه\s*ای|چیپسی|قنادی|پخت|ذوب|کوورتور|بلوکی', 'application', 'baking', $evidence );
	$is_confectionery = sp_var_match( $clean_text, 'کادویی|پذیرایی|مغزدار|فندقی|بادامی|پسته\s*ای|ویفر|بیسکویت|دراژه|اسمارتیز|تافی|کرانچی|تخم\s*مرغ\s+شکلاتی|بار|نارگیلی|توت\s*فرنگی|پرتقالی|نعنایی', 'application', 'confectionery', $evidence );

	$application = $is_confectionery ? 'confectionery' : ( $is_baking ? 'baking' : 'unknown' );

	$physical_form = 'unknown';
	foreach ( array( 'block' => 'تخته\s*ای|بلوکی', 'coin' => 'سکه\s*ای', 'chip' => 'چیپسی|اشکی', 'gift_box' => 'کادویی|جعبه\s*ای' ) as $pf_k => $pf_re ) {
		if ( sp_var_match( $combined, $pf_re, 'physical_form', $pf_k, $evidence ) ) {
			$physical_form = $pf_k;
			break;
		}
	}

	$attributes = array(
		'chocolate_type' => $chocolate_type,
		'cocoa_percent'  => $cocoa_percent,
		'formulation'    => $formulation,
		'application'    => $application,
		'physical_form'  => $physical_form,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'chocolate_contradictory', 'شکلات با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	if ( 'confectionery' === $application ) {
		$exclusions[] = 'confectionery_chocolate_excluded_for_baking';
	}
	if ( 'chocolate' === $ingredient_key && in_array( $chocolate_type, array( 'milk', 'white' ), true ) ) {
		$exclusions[] = 'non_dark_chocolate_excluded_for_dark_chocolate';
	} elseif ( 'whitechoc' === $ingredient_key && in_array( $chocolate_type, array( 'dark', 'milk' ), true ) ) {
		$exclusions[] = 'non_white_chocolate_excluded_for_white_chocolate';
	}

	if ( 'unknown' === $chocolate_type ) {
		return sp_var_result( $ingredient_key, 'chocolate_unspecified', 'شکلات (نوع تلخ/شیری/سفید نامشخص)', $attributes, 'low', true, $exclusions, $evidence );
	}

	$type_fa = array(
		'dark'  => 'شکلات تلخ',
		'milk'  => 'شکلات شیری',
		'white' => 'شکلات سفید',
	)[ $chocolate_type ];

	$suffix_id = '';
	$suffix_fa = '';
	if ( 'confectionery' === $application ) {
		$suffix_id = '_confectionery';
		$suffix_fa = ' پذیرایی';
	} else {
		if ( 'compound' === $formulation ) {
			$suffix_id .= '_compound';
			$suffix_fa .= ' کامپاند';
		} elseif ( 'real' === $formulation ) {
			$suffix_id .= '_real';
			$suffix_fa .= ' واقعی (کوورتور)';
		}
		if ( 'baking' === $application ) {
			$suffix_id .= '_baking';
			$suffix_fa .= ' قنادی';
		}
	}

	return sp_var_result(
		$ingredient_key,
		'chocolate_' . $chocolate_type . $suffix_id,
		$type_fa . $suffix_fa,
		$attributes,
		'high',
		false,
		$exclusions,
		$evidence
	);
}

/* ==========================================================================
 * GROUP 5: FLOUR ('flour')
 * ========================================================================== */

/**
 * Classify flour variants (pastry, all-purpose, bread, whole wheat, self-raising).
 *
 * @param string              $ingredient_key Target key ('flour').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_flour( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	// Guard non-wheat flours and breadcrumbs.
	if ( sp_var_match( $clean_text, 'سوخاری|برنج|نخود(?:چی)?|ذرت|جو(?:\s+دوسر)?|بادام|سویا|سنجد|فندق|نارگیل|سیب\s*زمینی', 'grain', 'non_wheat', $evidence ) ) {
		$exclusions[] = 'non_wheat_or_breadcrumb_flour_excluded';
		return sp_var_result(
			$ingredient_key,
			'flour_non_wheat',
			'آرد غیرگندم یا سوخاری',
			array(
				'flour_type'       => 'non_wheat',
				'grain'            => 'non_wheat',
				'bran_status'      => 'unknown',
				'leavening'        => 'unknown',
				'extraction_grade' => 'unknown',
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	$is_self_raising = sp_var_match( $combined, 'خود\s*ور\s*آور|خود\s*پف|آرد\s+کیک\s+با\s+بیکینگ|مخصوص\s+کیک\s+با\s+بیکینگ|بیکینگ\s+پودردار', 'flour_type', 'self_raising', $evidence );
	$is_whole_wheat  = sp_var_match( $combined, 'سبوس\s*دار|گندم\s+کامل|آرد\s+کامل|قهوه\s*ای', 'flour_type', 'whole_wheat', $evidence );
	$is_bread        = sp_var_match( $combined, 'نانوایی|سنگک|بربری|لواش|تافتون|ستاره|فانتزی|مخصوص\s+نان', 'flour_type', 'bread', $evidence );
	$is_pastry       = sp_var_match( $combined, 'شیرینی\s*پزی|قنادی|مخصوص\s+شیرینی|نول|سه\s+صفر|(?<![\d.])000(?![\d.])', 'flour_type', 'pastry', $evidence );
	$is_explicit_ap  = sp_var_match( $combined, 'همه\s*منظوره|چند\s*منظوره|مخصوص\s+آشپزی', 'flour_type', 'all_purpose', $evidence );
	$is_all_purpose  = $is_explicit_ap;

	if ( ( $is_pastry || $is_explicit_ap ) && $is_whole_wheat ) {
		$contradictions[] = 'refined_white_and_whole_wheat_conflict';
	}
	if ( $is_self_raising && sp_var_match( $combined, 'بدون\s+بیکینگ\s+پودر|فاقد\s+حجم\s+دهنده', 'leavening', 'unleavened', $evidence ) ) {
		$contradictions[] = 'self_raising_and_unleavened_conflict';
	}

	$extraction_grade = 'unknown';
	if ( preg_match( '~(?<![\p{L}\d.])(?:سه\s+صفر|000|نول)(?![\p{L}\d.])~iu', $combined ) ) {
		$extraction_grade = '000_nol';
	} elseif ( preg_match( '~(?<![\p{L}])ستاره(?![\p{L}])~iu', $combined ) ) {
		$extraction_grade = 'setareh';
	}

	$bran_status = $is_whole_wheat ? 'whole_grain_with_bran' : ( ( $is_pastry || $is_all_purpose ) ? 'refined_white' : 'unknown' );
	$leavening   = $is_self_raising ? 'self_raising' : 'unknown';

	$flour_type = 'unknown';
	if ( $is_self_raising ) {
		$flour_type = 'self_raising';
	} elseif ( $is_whole_wheat ) {
		$flour_type = 'whole_wheat';
	} elseif ( $is_bread && ! $is_pastry ) {
		$flour_type = 'bread';
	} elseif ( $is_pastry ) {
		$flour_type = 'pastry';
	} elseif ( $is_all_purpose ) {
		$flour_type = 'all_purpose';
	}

	$attributes = array(
		'flour_type'       => empty( $contradictions ) ? $flour_type : 'contradictory',
		'grain'            => 'wheat',
		'bran_status'      => $bran_status,
		'leavening'        => $leavening,
		'extraction_grade' => $extraction_grade,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'flour_contradictory', 'آرد با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	if ( 'self_raising' === $flour_type ) {
		$exclusions[] = 'self_raising_flour_excluded_for_plain_flour';
		return sp_var_result( $ingredient_key, 'flour_self_raising', 'آرد کیک (خودورآور)', $attributes, 'high', false, $exclusions, $evidence );
	}
	if ( 'whole_wheat' === $flour_type ) {
		$exclusions[] = 'whole_wheat_flour_excluded_for_white_flour';
		return sp_var_result( $ingredient_key, 'flour_whole_wheat', 'آرد گندم کامل (سبوس‌دار)', $attributes, 'high', false, $exclusions, $evidence );
	}
	if ( 'bread' === $flour_type ) {
		$exclusions[] = 'bread_flour_excluded_for_pastry_flour';
		return sp_var_result( $ingredient_key, 'flour_bread', 'آرد نانوایی', $attributes, 'high', false, $exclusions, $evidence );
	}
	if ( 'pastry' === $flour_type ) {
		return sp_var_result( $ingredient_key, 'flour_pastry', 'آرد شیرینی‌پزی (سه صفر / نول)', $attributes, 'high', false, $exclusions, $evidence );
	}
	if ( 'all_purpose' === $flour_type ) {
		return sp_var_result( $ingredient_key, 'flour_all_purpose', 'آرد سفید همه‌منظوره', $attributes, 'high', false, $exclusions, $evidence );
	}

	return sp_var_result( $ingredient_key, 'flour_unspecified', 'آرد (نوع کاربرد نامشخص)', $attributes, 'low', true, $exclusions, $evidence );
}

/* ==========================================================================
 * GROUP 6: OIL ('oil', 'solidoil')
 * ========================================================================== */

/**
 * Classify oil variants (frying oil, cooking oil, olive oil, sesame oil, solid shortening).
 *
 * @param string              $ingredient_key Target key ('oil' or 'solidoil').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_oil( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	// Guard sprays and non-standard specialty oils.
	if ( sp_var_match( $clean_text, 'اسپری\s+روغن|روغن\s+اسپری|ماساژ|مو|پوست', 'physical_state', 'spray_or_cosmetic', $evidence ) ) {
		$exclusions[] = 'spray_or_non_culinary_oil_excluded';
		return sp_var_result(
			$ingredient_key,
			'oil_specialty_other',
			'اسپری یا روغن غیرپخت‌وپز',
			array(
				'oil_category'     => 'specialty_other',
				'botanical_source' => 'unknown',
				'physical_state'   => 'spray',
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	if ( sp_var_match( $combined, 'حیوانی|کرمانشاهی|روغن\s+زرد', 'botanical_source', 'animal_ghee', $evidence ) ) {
		$exclusions[] = 'animal_ghee_excluded';
		return sp_var_result(
			$ingredient_key,
			'oil_animal_ghee',
			'روغن حیوانی (کرمانشاهی)',
			array(
				'oil_category'     => 'animal_ghee',
				'botanical_source' => 'animal',
				'physical_state'   => 'semi_solid',
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	if ( sp_var_match( $clean_text, 'بذر\s+کتان|کتان|هسته\s+انگور|نارگیل|بادام|سبوس\s+برنج|آووکادو', 'botanical_source', 'specialty_seed', $evidence ) ) {
		$exclusions[] = 'specialty_seed_oil_excluded';
		return sp_var_result(
			$ingredient_key,
			'oil_specialty_other',
			'روغن تخصصی گیاهی',
			array(
				'oil_category'     => 'specialty_other',
				'botanical_source' => 'specialty_seed',
				'physical_state'   => 'liquid',
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	$is_olive  = sp_var_match( $combined, 'زیتون', 'botanical_source', 'olive', $evidence );
	$is_sesame = sp_var_match( $combined, 'کنجد|ارده', 'botanical_source', 'sesame', $evidence );
	if ( $is_olive && $is_sesame ) {
		$contradictions[] = 'olive_and_sesame_conflict';
	}

	$is_solid  = sp_var_match( $combined, 'نیمه\s*جامد|جامد|قنادی\s+صاف|روغن\s+صاف', 'physical_state', 'solid', $evidence );
	$is_liquid = sp_var_match( $combined, 'مایع', 'physical_state', 'liquid', $evidence );
	if ( $is_solid && $is_liquid ) {
		$contradictions[] = 'solid_and_liquid_oil_conflict';
	}

	$is_frying  = sp_var_match( $combined, 'سرخ\s*کردنی|مخصوص\s+سرخ\s+کردن', 'usage', 'frying', $evidence );
	$is_cooking = sp_var_match( $combined, 'پخت\s*و\s*پز|مخصوص\s+پخت|سالاد\s+و\s+پخت', 'usage', 'cooking', $evidence );

	$botanical = 'unknown';
	if ( $is_olive ) {
		$botanical = 'olive';
	} elseif ( $is_sesame ) {
		$botanical = 'sesame';
	} else {
		foreach ( array( 'sunflower' => 'آفتابگردان', 'canola' => 'کانولا|کلزا', 'corn' => 'ذرت', 'soybean' => 'سویا', 'mixed_vegetable' => 'نباتی|مخلوط' ) as $b_k => $b_re ) {
			if ( sp_var_match( $combined, $b_re, 'botanical_source', $b_k, $evidence ) ) {
				$botanical = $b_k;
				break;
			}
		}
	}

	$refinement = 'unknown';
	if ( $is_olive ) {
		if ( sp_var_match( $combined, 'فرابکر', 'refinement', 'extra_virgin', $evidence ) ) {
			$refinement = 'extra_virgin';
		} elseif ( sp_var_match( $combined, 'بکر', 'refinement', 'virgin', $evidence ) ) {
			$refinement = 'virgin';
		} elseif ( sp_var_match( $combined, 'تصفیه\s+شده|بدون\s+بو', 'refinement', 'refined', $evidence ) ) {
			$refinement = 'refined';
		}
	}

	$physical_state = $is_solid ? 'solid' : ( ( $is_liquid || $is_olive || $is_sesame || $is_frying || $is_cooking ) ? 'liquid' : 'unknown' );

	$oil_category = 'unknown';
	if ( $is_olive ) {
		$oil_category = 'olive';
	} elseif ( $is_sesame ) {
		$oil_category = 'sesame';
	} elseif ( $is_solid ) {
		$oil_category = 'solid_shortening';
	} elseif ( $is_frying ) {
		$oil_category = 'frying';
	} elseif ( $is_cooking ) {
		$oil_category = 'cooking';
	}

	$attributes = array(
		'oil_category'     => empty( $contradictions ) ? $oil_category : 'contradictory',
		'botanical_source' => $botanical,
		'physical_state'   => $physical_state,
		'refinement'       => $refinement,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'oil_contradictory', 'روغن با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	// Cross-key exclusions ('oil' = standard liquid cooking/frying vegetable oil; 'solidoil' = solid shortening).
	if ( 'oil' === $ingredient_key ) {
		if ( 'olive' === $oil_category ) {
			$exclusions[] = 'olive_oil_excluded_for_standard_liquid_oil';
		} elseif ( 'sesame' === $oil_category ) {
			$exclusions[] = 'sesame_oil_excluded_for_standard_liquid_oil';
		} elseif ( 'solid_shortening' === $oil_category ) {
			$exclusions[] = 'solid_shortening_excluded_for_liquid_oil';
		}
	} elseif ( 'solidoil' === $ingredient_key && 'solid_shortening' !== $oil_category && 'unknown' !== $oil_category ) {
		$exclusions[] = 'liquid_oil_excluded_for_solid_shortening';
	}

	$map = array(
		'frying'           => array( 'oil_frying', 'روغن مایع سرخ‌کردنی' ),
		'cooking'          => array( 'oil_cooking', 'روغن مایع پخت‌وپز' ),
		'olive'            => array( 'oil_olive', 'روغن زیتون' ),
		'sesame'           => array( 'oil_sesame', 'روغن کنجد' ),
		'solid_shortening' => array( 'oil_solid_shortening', 'روغن جامد / نیمه‌جامد' ),
	);

	if ( isset( $map[ $oil_category ] ) ) {
		return sp_var_result( $ingredient_key, $map[ $oil_category ][0], $map[ $oil_category ][1], $attributes, 'high', false, $exclusions, $evidence );
	}

	return sp_var_result( $ingredient_key, 'oil_unspecified', 'روغن (نوع نامشخص)', $attributes, 'low', true, $exclusions, $evidence );
}

/* ==========================================================================
 * GROUP 7: CHEESE ('cheese', 'whitecheese', 'creamcheese', 'mascarpone')
 * ========================================================================== */

/**
 * Classify cheese variants (cream cheese, white cheese, pizza cheese, mozzarella, feta, sheep milk cheese).
 *
 * @param string              $ingredient_key Target key ('cheese', 'whitecheese', 'creamcheese', 'mascarpone').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_cheese( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	$is_cream      = sp_var_match( $combined, 'خامه\s*ای|ویلی|کرمی', 'cheese_type', 'cream_cheese', $evidence );
	$is_mascarpone = sp_var_match( $combined, 'ماسکارپونه', 'cheese_type', 'mascarpone', $evidence );
	$is_pizza      = sp_var_match( $combined, 'پیتزا|پروسس\s+رنده|مخلوط\s+پیتزا|تاپینگ\s+پیتزا', 'cheese_type', 'pizza_cheese', $evidence );
	$is_mozzarella = sp_var_match( $combined, 'موزارلا|موتزارلا', 'cheese_type', 'mozzarella', $evidence );
	$is_feta       = sp_var_match( $combined, 'فتا', 'cheese_type', 'feta', $evidence );
	$is_sheep      = sp_var_match( $combined, 'گوسفند(?:ی)?|لیقوان|میقان|تبریز\s+سنتی\s+گوسفندی', 'milk_source', 'sheep', $evidence );
	$is_white      = sp_var_match( $combined, 'پنیر\s+سفید|سفید\s+ایرانی|سفید\s+پاستوریزه|آمل', 'cheese_type', 'white_cheese', $evidence );

	$is_other_spec = sp_var_match( $combined, 'پارمزان|پارمسان|چدار|گودا|ورقه\s*ای|پستو|کبابی|حلومی|بوترکیزه|کممبر|بلوچیز', 'cheese_type', 'other_specialty', $evidence );

	if ( $is_cream && ( $is_pizza || $is_sheep ) ) {
		$contradictions[] = 'cream_cheese_and_pizza_or_sheep_conflict';
	}
	if ( $is_mascarpone && ( $is_pizza || $is_feta || $is_sheep ) ) {
		$contradictions[] = 'mascarpone_and_brined_or_pizza_conflict';
	}

	$milk_source = $is_sheep ? 'sheep' : ( sp_var_match( $combined, 'گاوی|شیر\s+گاو', 'milk_source', 'cow', $evidence ) ? 'cow' : ( sp_var_match( $combined, 'بز', 'milk_source', 'goat', $evidence ) ? 'goat' : 'unknown' ) );
	if ( $is_sheep && 'cow' === $milk_source ) {
		$contradictions[] = 'sheep_and_cow_milk_conflict';
	}

	// Independent fat, salt, flavor, and physical form attributes.
	$fat_level = 'unknown';
	if ( sp_var_match( $combined, 'کم\s*چرب', 'fat_level', 'low_fat', $evidence ) ) {
		$fat_level = 'low_fat';
	} elseif ( sp_var_match( $combined, 'پر\s*چرب', 'fat_level', 'full_fat', $evidence ) ) {
		$fat_level = 'full_fat';
	}
	$fat_percent = sp_var_extract_fat_percent( $clean_text, $metadata, $evidence );

	$salt_level = 'unknown';
	if ( sp_var_match( $combined, 'کم\s*نمک', 'salt_level', 'low_salt', $evidence ) ) {
		$salt_level = 'low_salt';
	} elseif ( sp_var_match( $combined, 'بدون\s+نمک|بی\s*نمک', 'salt_level', 'unsalted', $evidence ) ) {
		$salt_level = 'unsalted';
	}

	$is_flavored = sp_var_match( $clean_text, 'سبزیجات|گردو(?:یی)?|سیر|فلفلی|طعم\s*دار|زیره|سیاه\s*دانه', 'flavored', true, $evidence );
	if ( $is_flavored ) {
		$exclusions[] = 'flavored_cheese_excluded';
	}

	$form = 'unknown';
	foreach ( array( 'shredded' => 'رنده\s+شده|رنده', 'sliced' => 'ورقه\s*ای', 'tub' => 'لیوانی|سطلی' ) as $fm_k => $fm_re ) {
		if ( sp_var_match( $combined, $fm_re, 'form', $fm_k, $evidence ) ) {
			$form = $fm_k;
			break;
		}
	}

	// Resolve primary cheese variant while keeping secondary traits in `attributes`.
	$primary_type = 'unknown';
	if ( $is_mascarpone ) {
		$primary_type = 'mascarpone';
	} elseif ( $is_cream ) {
		$primary_type = 'cream_cheese';
	} elseif ( $is_sheep ) {
		$primary_type = 'sheep_milk_cheese';
	} elseif ( $is_mozzarella && ! $is_pizza ) {
		$primary_type = 'mozzarella';
	} elseif ( $is_pizza ) {
		$primary_type = 'pizza_cheese';
	} elseif ( $is_feta ) {
		$primary_type = 'feta';
	} elseif ( $is_white ) {
		$primary_type = 'white_cheese';
	} elseif ( $is_other_spec ) {
		$primary_type = 'other_specialty';
	}

	$attributes = array(
		'cheese_type'    => empty( $contradictions ) ? $primary_type : 'contradictory',
		'has_mozzarella' => $is_mozzarella,
		'is_feta_style'  => $is_feta,
		'milk_source'    => $milk_source,
		'fat_level'      => $fat_level,
		'fat_percent'    => $fat_percent,
		'salt_level'     => $salt_level,
		'flavored'       => $is_flavored,
		'form'           => $form,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'cheese_contradictory', 'پنیر با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	// Enforce Soodpaz ingredient_key compatibility.
	if ( 'creamcheese' === $ingredient_key && 'cream_cheese' !== $primary_type ) {
		$exclusions[] = 'incompatible_with_cream_cheese';
	} elseif ( 'mascarpone' === $ingredient_key && 'mascarpone' !== $primary_type ) {
		$exclusions[] = 'incompatible_with_mascarpone';
	} elseif ( 'cheese' === $ingredient_key && ! in_array( $primary_type, array( 'pizza_cheese', 'mozzarella' ), true ) ) {
		$exclusions[] = 'incompatible_with_pizza_cheese';
	} elseif ( 'cheese' === $ingredient_key && 'sliced' === $form ) {
		$exclusions[] = 'sliced_cheese_excluded_for_pizza_cheese';
	} elseif ( 'whitecheese' === $ingredient_key && ! in_array( $primary_type, array( 'white_cheese', 'feta' ), true ) ) {
		$exclusions[] = 'incompatible_with_standard_white_cheese';
	}

	$variant_map = array(
		'cream_cheese'      => array( 'cheese_cream', 'پنیر خامه‌ای' ),
		'white_cheese'      => array( 'cheese_white', 'پنیر سفید' ),
		'pizza_cheese'      => array( 'cheese_pizza', 'پنیر پیتزا' ),
		'mozzarella'        => array( 'cheese_mozzarella', 'پنیر موزارلا' ),
		'feta'              => array( 'cheese_feta', 'پنیر فتا' ),
		'sheep_milk_cheese' => array( 'cheese_sheep_milk', 'پنیر گوسفندی / لیقوان' ),
		'mascarpone'        => array( 'cheese_mascarpone', 'پنیر ماسکارپونه' ),
		'other_specialty'   => array( 'cheese_other_specialty', 'پنیر تخصصی متفرقه' ),
	);

	if ( isset( $variant_map[ $primary_type ] ) ) {
		return sp_var_result( $ingredient_key, $variant_map[ $primary_type ][0], $variant_map[ $primary_type ][1], $attributes, 'high', false, $exclusions, $evidence );
	}

	return sp_var_result( $ingredient_key, 'cheese_unspecified', 'پنیر (نوع نامشخص)', $attributes, 'low', true, $exclusions, $evidence );
}

/* ==========================================================================
 * GROUP 8: RICE ('rice')
 * ========================================================================== */

/**
 * Classify rice variants (Iranian rice, Indian rice, Pakistani rice, broken rice, premium named varieties).
 *
 * @param string              $ingredient_key Target key ('rice').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_rice( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	$iranian_varieties = array(
		'hashemi'       => 'هاشمی',
		'tarom'         => 'طارم',
		'dom_siah'      => 'دم\s*سیاه',
		'sadri'         => 'صدری',
		'ali_kazemi'    => 'علی\s*کاظمی',
		'ambarboo'      => 'عنبر\s*بو',
		'fajr'          => 'فجر',
		'shiroodi'      => 'شیرودی',
		'binam'         => 'بینام',
		'fereydunkenar' => 'فریدون\s*کنار',
	);

	$matched_ir_varieties = array();
	foreach ( $iranian_varieties as $v_key => $v_re ) {
		if ( sp_var_match( $combined, $v_re, 'variety', $v_key, $evidence ) ) {
			$matched_ir_varieties[] = $v_key;
		}
	}

	$is_iranian_explicit = sp_var_match( $combined, 'ایرانی|ایران|شمال|گیلان|مازندران|آستانه|رشت', 'origin', 'iranian', $evidence );
	$is_indian           = sp_var_match( $combined, 'هندی|هند|1121|برنج\s+دانه\s+بلند\s+هندی', 'origin', 'indian', $evidence );
	$is_pakistani        = sp_var_match( $combined, 'پاکستانی|پاکستان|باسمه|باسمتی\s+پاکستانی', 'origin', 'pakistani', $evidence );
	$is_thai_other       = sp_var_match( $combined, 'تایلندی|اروگوئه|خارجی', 'origin', 'other_imported', $evidence );

	$is_iranian = $is_iranian_explicit || ! empty( $matched_ir_varieties );

	$origin_count = ( $is_iranian ? 1 : 0 ) + ( $is_indian ? 1 : 0 ) + ( $is_pakistani ? 1 : 0 ) + ( $is_thai_other ? 1 : 0 );
	if ( $origin_count > 1 ) {
		$contradictions[] = 'multiple_country_origins_claimed';
	}

	$is_broken = sp_var_match( $combined, 'نیم\s*دانه|شکسته|لاشه|سر\s*لاشه|خرد', 'grain_integrity', 'broken', $evidence );
	$is_whole  = sp_var_match( $combined, 'کامل\s+اعلا|تمام\s*دانه|دانه\s+بلند\s+ممتاز', 'grain_integrity', 'whole', $evidence );
	if ( $is_broken && sp_var_match( $combined, 'تمام\s*دانه|بدون\s+شکستگی', 'grain_integrity', 'unbroken_claim', $evidence ) ) {
		$contradictions[] = 'broken_and_unbroken_grain_conflict';
	}

	$is_smoked = sp_var_match( $combined, 'دودی', 'smoked', true, $evidence );
	$is_brown  = sp_var_match( $combined, 'قهوه\s*ای|سبوس\s*دار', 'husk_type', 'brown', $evidence );

	$origin = 'unknown';
	if ( 1 === $origin_count ) {
		$origin = $is_iranian ? 'iranian' : ( $is_indian ? 'indian' : ( $is_pakistani ? 'pakistani' : 'other_imported' ) );
	} elseif ( $origin_count > 1 ) {
		$origin = 'contradictory';
	}

	$premium_varieties = array( 'hashemi', 'tarom', 'dom_siah', 'sadri', 'ali_kazemi' );
	$primary_variety   = ! empty( $matched_ir_varieties ) ? $matched_ir_varieties[0] : 'unknown';
	$is_premium_named  = in_array( $primary_variety, $premium_varieties, true );

	$attributes = array(
		'origin'          => $origin,
		'variety'         => $primary_variety,
		'all_varieties'   => $matched_ir_varieties,
		'is_premium'      => $is_premium_named,
		'grain_integrity' => $is_broken ? 'broken' : ( $is_whole ? 'whole' : 'unknown' ),
		'smoked'          => $is_smoked,
		'husk_type'       => $is_brown ? 'brown' : 'white_or_unspecified',
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'rice_contradictory', 'برنج با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	if ( $is_smoked ) {
		$exclusions[] = 'smoked_rice_excluded';
	}
	if ( $is_brown ) {
		$exclusions[] = 'brown_rice_excluded';
	}

	if ( $is_broken ) {
		$exclusions[] = 'broken_rice_excluded_for_standard_rice';
		return sp_var_result( $ingredient_key, 'rice_broken', 'برنج نیم‌دانه / شکسته', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'indian' === $origin ) {
		$exclusions[] = 'indian_rice_excluded_for_iranian_rice';
		return sp_var_result( $ingredient_key, 'rice_indian', 'برنج هندی', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'pakistani' === $origin ) {
		$exclusions[] = 'pakistani_rice_excluded_for_iranian_rice';
		return sp_var_result( $ingredient_key, 'rice_pakistani', 'برنج پاکستانی', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'other_imported' === $origin ) {
		$exclusions[] = 'imported_rice_excluded_for_iranian_rice';
		return sp_var_result( $ingredient_key, 'rice_imported_other', 'برنج خارجی', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_smoked || $is_brown ) {
		return sp_var_result( $ingredient_key, 'rice_brown_or_specialty', 'برنج دودی یا قهوه‌ای', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'iranian' === $origin ) {
		if ( $is_premium_named ) {
			return sp_var_result( $ingredient_key, 'rice_iranian_premium', 'برنج ایرانی ممتاز (' . $primary_variety . ')', $attributes, 'high', false, $exclusions, $evidence );
		}
		return sp_var_result( $ingredient_key, 'rice_iranian', 'برنج ایرانی', $attributes, 'high', false, $exclusions, $evidence );
	}

	return sp_var_result( $ingredient_key, 'rice_unspecified', 'برنج (منشأ ایرانی/خارجی نامشخص)', $attributes, 'low', true, $exclusions, $evidence );
}

/* ==========================================================================
 * GROUP 9: EGGS ('egg')
 * ========================================================================== */

/**
 * Classify egg variants (standard chicken eggs, explicit size & grade, organic, local, quail).
 *
 * @param string              $ingredient_key Target key ('egg').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_egg( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	// Guard processed egg products or chocolate eggs.
	if ( sp_var_match( $clean_text, 'شکلاتی|شانسی|پودر\s+(?:سفیده|زرده|تخم\s*مرغ)|(?:سفیده|زرده|مایع)\s+تخم\s*مرغ|پخته|آب\s*پز|نیمرو|تخم\s*مرغ\s+مایع', 'product_form', 'processed_or_confectionery', $evidence ) ) {
		$exclusions[] = 'non_whole_raw_egg_excluded';
		return sp_var_result(
			$ingredient_key,
			'egg_other_bird_or_processed',
			'فرآورده تخم‌مرغ یا تخم‌مرغ شکلاتی',
			array(
				'bird_species'    => 'unknown',
				'production_type' => 'processed',
				'size'            => 'unknown',
				'grade'           => 'unknown',
			),
			'high',
			false,
			$exclusions,
			$evidence
		);
	}

	$is_quail      = sp_var_match( $combined, 'بلدرچین', 'bird_species', 'quail', $evidence );
	$is_other_bird = sp_var_match( $combined, 'اردک|غاز|شتر\s*مرغ|کبک|قرقاول', 'bird_species', 'other_bird', $evidence );
	$is_chicken    = sp_var_match( $combined, 'تخم\s*مرغ', 'bird_species', 'chicken', $evidence );

	if ( $is_quail && $is_other_bird ) {
		$contradictions[] = 'multiple_bird_species_conflict';
	}

	$is_organic    = sp_var_match( $combined, 'ارگانیک|organic', 'production_type', 'organic', $evidence );
	$is_local      = sp_var_match( $combined, 'محلی|بومی|روستایی', 'production_type', 'local', $evidence );
	$is_industrial = sp_var_match( $combined, 'ماشینی|صنعتی', 'production_type', 'industrial', $evidence );

	if ( $is_local && $is_industrial ) {
		$contradictions[] = 'local_and_industrial_egg_conflict';
	}

	// Explicit size extraction only when stated.
	$sizes = array();
	if ( sp_var_match( $combined, 'جامبو|خیلی\s+درشت|فوق\s+درشت|xl|jumbo', 'size', 'extra_large', $evidence ) ) {
		$sizes[] = 'extra_large';
	}
	if ( sp_var_match( $combined, 'سایز\s+بزرگ|(?<!خیلی )(?<!فوق )درشت|لارج|large', 'size', 'large', $evidence ) ) {
		$sizes[] = 'large';
	}
	if ( sp_var_match( $combined, 'متوسط|مدیوم|medium', 'size', 'medium', $evidence ) ) {
		$sizes[] = 'medium';
	}
	if ( sp_var_match( $combined, 'کوچک|ریز|اسمال|small', 'size', 'small', $evidence ) ) {
		$sizes[] = 'small';
	}
	if ( count( $sizes ) > 1 ) {
		$contradictions[] = 'conflicting_egg_sizes';
	}
	$size = 1 === count( $sizes ) ? $sizes[0] : 'unknown';

	// Explicit grade extraction only when stated (e.g. "گرید A", "درجه یک", "ممتاز").
	$grades = array();
	$grade_tokens = array();
	preg_match_all( '~(?<!\p{L})(?:گرید|درجه)\s*(AA|A|B|1|یک|ممتاز)(?![\p{L}\d])~iu', $clean_text, $matches );
	foreach ( $matches[1] as $i => $token ) {
		$grade_tokens[] = array( $token, $matches[0][ $i ], 'title' );
	}
	if ( isset( $metadata['grade'] ) ) {
		$token = is_scalar( $metadata['grade'] ) && ! is_bool( $metadata['grade'] ) ? sp_var_normalize_text( (string) $metadata['grade'] ) : '';
		$grade_tokens[] = array( $token, $token, 'metadata' );
	}
	foreach ( $grade_tokens as list( $raw_grade, $token, $source ) ) {
		$value = strtoupper( $raw_grade );
		if ( ! in_array( $value, array( 'AA', 'A', 'B', '1', 'یک', 'ممتاز', 'PREMIUM' ), true ) ) {
			$contradictions[] = 'unsupported_grade';
			continue;
		}
		$value = array( 'یک' => '1', 'ممتاز' => 'premium', 'PREMIUM' => 'premium' )[ $value ] ?? $value;
		$grades[ $value ] = $value;
		$evidence[] = array( 'attribute' => 'grade', 'value' => $value, 'token' => $token, 'source' => $source );
	}
	if ( count( $grades ) > 1 ) {
		$contradictions[] = 'conflicting_egg_grades';
	}
	$grade = 1 === count( $grades ) ? reset( $grades ) : 'unknown';

	// Enriched / double-yolk traits (financially distinct from standard chicken eggs).
	$is_enriched    = sp_var_match( $combined, 'امگا\s*3|امگا|غنی\s+شده|سلنیوم|ویتامین\s*d|ویتامینه', 'enriched', true, $evidence );
	$is_double_yolk = sp_var_match( $combined, 'دو\s*زرده', 'yolk_type', 'double_yolk', $evidence );

	$bird_species    = $is_quail ? 'quail' : ( $is_other_bird ? 'other_bird' : ( $is_chicken ? 'chicken' : 'unknown' ) );
	$production_type = $is_organic ? 'organic' : ( $is_local ? 'local' : 'standard' );

	$attributes = array(
		'bird_species'    => $bird_species,
		'production_type' => $production_type,
		'size'            => $size,
		'grade'           => $grade,
		'enriched'        => $is_enriched,
		'yolk_type'       => $is_double_yolk ? 'double_yolk' : 'standard_or_unspecified',
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'egg_contradictory', 'تخم‌مرغ با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	if ( 'quail' === $bird_species ) {
		$exclusions[] = 'quail_egg_excluded_for_chicken_egg';
		return sp_var_result( $ingredient_key, 'egg_quail', 'تخم بلدرچین', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'other_bird' === $bird_species ) {
		$exclusions[] = 'non_chicken_egg_excluded';
		return sp_var_result( $ingredient_key, 'egg_other_bird_or_processed', 'تخم سایر پرندگان', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_organic ) {
		$exclusions[] = 'organic_egg_excluded_for_standard_egg';
		return sp_var_result( $ingredient_key, 'egg_organic', 'تخم‌مرغ ارگانیک', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_local ) {
		$exclusions[] = 'local_egg_excluded_for_standard_egg';
		return sp_var_result( $ingredient_key, 'egg_local', 'تخم‌مرغ محلی / بومی', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_enriched || $is_double_yolk ) {
		$exclusions[] = 'enriched_or_double_yolk_egg_excluded';
		return sp_var_result( $ingredient_key, 'egg_enriched_specialty', 'تخم‌مرغ غنی‌شده یا دوزرده', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'chicken' === $bird_species ) {
		return sp_var_result( $ingredient_key, 'egg_chicken_standard', 'تخم‌مرغ استاندارد', $attributes, 'high', false, $exclusions, $evidence );
	}

	return sp_var_result( $ingredient_key, 'egg_unspecified', 'تخم‌مرغ (مشخصات نامعلوم)', $attributes, 'low', true, $exclusions, $evidence );
}

/* ==========================================================================
 * GROUP 10: YOGURT ('yogurt')
 * ========================================================================== */

/**
 * Classify yogurt variants (full fat, low fat, Greek, strained, flavored).
 *
 * @param string              $ingredient_key Target key ('yogurt').
 * @param string              $clean_text     Size-stripped & brand-masked title.
 * @param string              $meta_text      Normalized metadata text.
 * @param array<string,mixed> $metadata       Raw metadata.
 * @return array<string,mixed>
 */
function sp_var_classify_yogurt( string $ingredient_key, string $clean_text, string $meta_text, array $metadata ): array {
	$evidence       = array();
	$exclusions     = array();
	$contradictions = array();
	$combined       = trim( $clean_text . ' ' . $meta_text );

	$fat_claims = array();
	if ( sp_var_match( $combined, 'پر\s*چرب', 'fat_level', 'full_fat', $evidence ) ) {
		$fat_claims[] = 'full_fat';
	}
	if ( sp_var_match( $combined, 'کم\s*چرب', 'fat_level', 'low_fat', $evidence ) ) {
		$fat_claims[] = 'low_fat';
	}
	if ( sp_var_match( $combined, 'نیم\s*چرب', 'fat_level', 'semi_skimmed', $evidence ) ) {
		$fat_claims[] = 'semi_skimmed';
	}
	if ( sp_var_match( $combined, 'بدون\s+چربی|فاقد\s+چربی|چربی\s+صفر', 'fat_level', 'skimmed', $evidence ) ) {
		$fat_claims[] = 'skimmed';
	}

	if ( count( $fat_claims ) > 1 ) {
		$contradictions[] = 'conflicting_yogurt_fat_levels';
	}
	$fat_level   = 1 === count( $fat_claims ) ? $fat_claims[0] : ( count( $fat_claims ) > 1 ? 'contradictory' : 'unknown' );
	$fat_percent = sp_var_extract_fat_percent( $clean_text, $metadata, $evidence );

	if ( null !== $fat_percent && 'skimmed' === $fat_level && $fat_percent > 0.5 ) {
		$contradictions[] = 'skimmed_yogurt_with_high_fat_percent';
	}

	$is_greek    = sp_var_match( $combined, 'یونانی', 'texture_style', 'greek', $evidence );
	$is_strained = sp_var_match( $combined, 'چکیده|کیسه\s*ای', 'texture_style', 'strained', $evidence );
	$is_creamy   = sp_var_match( $combined, 'خامه\s*ای', 'texture_style', 'creamy', $evidence );
	$is_stirred  = sp_var_match( $combined, 'همزده|هم\s+زده|سون', 'texture_style', 'stirred', $evidence );
	$is_set      = sp_var_match( $combined, 'ست|سنتی|دبه\s*ای', 'texture_style', 'set', $evidence );

	$is_probiotic = sp_var_match( $combined, 'پروبیوتیک', 'probiotic', true, $evidence );

	$flavor      = 'unknown';
	$is_flavored = false;
	$flavors_map = array(
		'shallot'  => 'موسیر',
		'cucumber' => 'خیار',
		'spinach'  => 'اسفناج|بورانی',
		'eggplant' => 'بادمجان|بادنجان',
		'herb'     => 'سبزیجات|دلال|نعناع|پونه|سیر',
		'fruity'   => 'میوه(?:\s*ای)?|توت\s*فرنگی|هلو|آلبالو|انبه|بلوبری',
		'flavored' => 'طعم\s*دار',
	);
	foreach ( $flavors_map as $fl_k => $fl_re ) {
		if ( sp_var_match( $clean_text, $fl_re, 'flavor', $fl_k, $evidence ) ) {
			$flavor      = $fl_k;
			$is_flavored = true;
			break;
		}
	}

	$explicit_plain = sp_var_match( $clean_text, 'ساده', 'flavor', 'plain', $evidence );
	if ( $explicit_plain && $is_flavored ) {
		$contradictions[] = 'plain_and_flavored_yogurt_conflict';
	} elseif ( $explicit_plain ) {
		$flavor = 'plain';
	}

	$texture_style = 'unknown';
	if ( $is_greek ) {
		$texture_style = 'greek';
	} elseif ( $is_strained ) {
		$texture_style = 'strained';
	} elseif ( $is_creamy ) {
		$texture_style = 'creamy';
	} elseif ( $is_stirred ) {
		$texture_style = 'stirred';
	} elseif ( $is_set ) {
		$texture_style = 'set';
	}

	$attributes = array(
		'fat_level'     => $fat_level,
		'fat_percent'   => $fat_percent,
		'texture_style' => $texture_style,
		'is_greek'      => $is_greek,
		'is_strained'   => $is_strained,
		'flavored'      => $is_flavored,
		'flavor'        => $flavor,
		'probiotic'     => $is_probiotic,
	);

	if ( ! empty( $contradictions ) ) {
		$attributes['contradictions'] = $contradictions;
		$exclusions[]                 = 'contradictory_attributes';
		return sp_var_result( $ingredient_key, 'yogurt_contradictory', 'ماست با مشخصات متناقض', $attributes, 'low', true, $exclusions, $evidence );
	}

	if ( $is_flavored ) {
		$exclusions[] = 'flavored_or_savory_yogurt_excluded';
		return sp_var_result( $ingredient_key, 'yogurt_flavored', 'ماست طعم‌دار / سبزیجات', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_greek ) {
		$exclusions[] = 'greek_yogurt_excluded_for_standard_yogurt';
		return sp_var_result( $ingredient_key, 'yogurt_greek', 'ماست یونانی', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_strained ) {
		$exclusions[] = 'strained_yogurt_excluded_for_standard_yogurt';
		return sp_var_result( $ingredient_key, 'yogurt_strained', 'ماست چکیده', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( $is_creamy ) {
		$exclusions[] = 'cream_yogurt_excluded_for_standard_yogurt';
		return sp_var_result( $ingredient_key, 'yogurt_creamy', 'ماست خامه‌ای', $attributes, 'high', false, $exclusions, $evidence );
	}

	if ( 'full_fat' === $fat_level ) {
		return sp_var_result( $ingredient_key, 'yogurt_full_fat', 'ماست پرچرب', $attributes, 'high', false, $exclusions, $evidence );
	}
	if ( 'low_fat' === $fat_level || 'semi_skimmed' === $fat_level ) {
		return sp_var_result(
			$ingredient_key,
			'low_fat' === $fat_level ? 'yogurt_low_fat' : 'yogurt_semi_skimmed',
			'low_fat' === $fat_level ? 'ماست کم‌چرب' : 'ماست نیم‌چرب',
			$attributes,
			'high',
			false,
			$exclusions,
			$evidence
		);
	}
	if ( 'skimmed' === $fat_level ) {
		return sp_var_result( $ingredient_key, 'yogurt_skimmed', 'ماست بدون چربی', $attributes, 'high', false, $exclusions, $evidence );
	}

	return sp_var_result( $ingredient_key, 'yogurt_unspecified', 'ماست ساده (درصد چربی نامشخص)', $attributes, 'medium', true, $exclusions, $evidence );
}

/* ==========================================================================
 * PUBLIC ENTRYPOINT
 * ========================================================================== */

/**
 * Classify a Persian food product title (and optional structured metadata) into a deterministic
 * ingredient variant with separated attributes, confidence level, review flag, exclusion reasons,
 * and lexical evidence.
 *
 * @param string              $ingredient_key Canonical Soodpaz ingredient key (e.g. 'milk', 'butter', 'chocolate').
 * @param string              $product_title  Raw Persian/Arabic/English product title.
 * @param array<string,mixed> $metadata       Product-specific type, brand_name, grade or percentages. Free-form category and marketing descriptions are ignored.
 * @return array{
 *     ingredient_key: string,
 *     variant_id: string,
 *     variant_name_fa: string,
 *     attributes: array<string,mixed>,
 *     confidence: string,
 *     needs_review: bool,
 *     exclusion_reasons: array<int,string>,
 *     matched_evidence: array<int,array<string,mixed>>
 * }
 */
function sp_classify_ingredient_variant(
	string $ingredient_key,
	string $product_title,
	array $metadata = array()
): array {
	$key        = trim( $ingredient_key );
	$norm_title = sp_var_normalize_text( $product_title );

	if ( '' === $key || ! preg_match( '/^[a-z0-9_]+$/', $key ) ) {
		return sp_var_result(
			$key,
			'invalid_ingredient',
			'شناسه ماده نامعتبر',
			array(),
			'low',
			true,
			array( 'invalid_ingredient_key' ),
			array()
		);
	}

	if ( '' === $norm_title ) {
		return sp_var_result(
			$key,
			$key . '_empty_title',
			'عنوان محصول خالی',
			array(),
			'low',
			true,
			array( 'empty_product_title' ),
			array()
		);
	}

	$size_split = sp_var_separate_package_size( $norm_title );
	$clean_text = sp_var_mask_confusable_brands( $size_split['clean_text'], $metadata );
	$meta_text  = sp_var_mask_confusable_brands( sp_var_metadata_text( $metadata ), $metadata );

	$group_dispatch = array(
		'milk'        => 'sp_var_classify_milk',
		'butter'      => 'sp_var_classify_butter',
		'margarine'   => 'sp_var_classify_butter',
		'cream'       => 'sp_var_classify_cream',
		'freshcream'  => 'sp_var_classify_cream',
		'chocolate'   => 'sp_var_classify_chocolate',
		'whitechoc'   => 'sp_var_classify_chocolate',
		'flour'       => 'sp_var_classify_flour',
		'oil'         => 'sp_var_classify_oil',
		'solidoil'    => 'sp_var_classify_oil',
		'cheese'      => 'sp_var_classify_cheese',
		'whitecheese' => 'sp_var_classify_cheese',
		'creamcheese' => 'sp_var_classify_cheese',
		'mascarpone'  => 'sp_var_classify_cheese',
		'rice'        => 'sp_var_classify_rice',
		'egg'         => 'sp_var_classify_egg',
		'yogurt'      => 'sp_var_classify_yogurt',
	);

	// A shared adjective such as "پرچرب" is not evidence of product identity.
	$anchors = array(
		'milk' => 'شیر(?:کاکایو|موز)?|پودر\s+شیر',
		'butter' => 'کره|مارگارین',
		'cream' => 'خامه|مینارین',
		'chocolate' => 'شکلات|چاکلت',
		'flour' => 'آرد',
		'oil' => 'روغن|شورتنینگ',
		'cheese' => 'پنیر|ماسکارپونه|موت?زارلا',
		'rice' => 'برنج',
		'egg' => 'تخم\s*(?:مرغ|بلدرچین|اردک|غاز|کبک|شتر\s*مرغ)',
		'yogurt' => 'ماست',
	);
	if ( isset( $group_dispatch[ $key ] ) ) {
		$family = substr( $group_dispatch[ $key ], strlen( 'sp_var_classify_' ) );
		if ( ! preg_match( '~(?<!\p{L})(?:' . $anchors[ $family ] . ')(?!\p{L})~u', $clean_text ) ) {
			return sp_var_result( $key, 'ingredient_mismatch', 'نیاز به بررسی نوع محصول', array( 'detected_package_tokens' => $size_split['package_tokens'] ), 'low', true, array( 'ingredient_mismatch' ), array() );
		}
		$fn                                              = $group_dispatch[ $key ];
		$result                                          = $fn( $key, $clean_text, $meta_text, $metadata );
		$result['attributes']['detected_package_tokens'] = $size_split['package_tokens'];
		foreach ( $result['matched_evidence'] as &$hit ) {
			if ( 'percentage_conflict' === $hit['attribute'] ) {
				$result['attributes']['contradictions'][] = 'ambiguous_' . $hit['value'];
				$result['needs_review'] = true;
				$result['confidence'] = 'low';
				$result['exclusion_reasons'][] = 'ambiguous_' . $hit['value'];
			} elseif ( 'title' === $hit['source'] && '' !== $meta_text && ! str_contains( $clean_text, $hit['token'] ) ) {
				$hit['source'] = 'metadata';
			}
		}
		unset( $hit );
		return $result;
	}

	// Fallback for other valid Soodpaz catalog ingredients outside the 10 multi-variant families.
	if ( function_exists( 'sp_ingredients' ) ) {
		$catalog = sp_ingredients();
		if ( ! isset( $catalog[ $key ] ) ) {
			return sp_var_result(
				$key,
				'unknown_ingredient',
				'ماده تعریف‌نشده',
				array( 'detected_package_tokens' => $size_split['package_tokens'] ),
				'low',
				true,
				array( 'unknown_ingredient_key' ),
				array()
			);
		}
		return sp_var_result(
			$key,
			$key . '_standard',
			$catalog[ $key ]['name'],
			array( 'detected_package_tokens' => $size_split['package_tokens'] ),
			'medium',
			false,
			array(),
			array()
		);
	}

	return sp_var_result(
		$key,
		$key . '_standard',
		$key,
		array( 'detected_package_tokens' => $size_split['package_tokens'] ),
		'medium',
		false,
		array(),
		array()
	);
}
