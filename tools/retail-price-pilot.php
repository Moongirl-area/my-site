<?php
/**
 * A2: isolated, read-only retailer probe. Never load WordPress or write prices.
 * Usage: php tools/retail-price-pilot.php --live > retail-pilot.json
 * Requires PHP CLI and ext-curl for live mode; manual verification is mandatory.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
define('ABSPATH', __DIR__);
function add_action(...$ignored): void {} // Do not register any cron or admin hooks.

foreach (['helpers', 'recipe-data', 'price-fetch', 'price-brands', 'price-aggregation', 'price-adapters'] as $module) {
    require_once __DIR__ . '/../theme/inc/' . $module . '.php';
}

const SP_PILOT_KEYS = ['egg', 'milk', 'butter', 'cream', 'flour', 'sugar', 'oil', 'rice', 'whitecheese', 'yogurt', 'chicken', 'tomatopaste'];
const SP_PILOT_MAX_BYTES = 1500000;

function sp_pilot_url(string $key): string {
    if (!in_array($key, SP_PILOT_KEYS, true)) {
        throw new InvalidArgumentException('Unknown pilot ingredient');
    }
    $query = sp_retail_map()[$key][0];
    $path = $query[0] === '@'
        ? 'categories/' . rawurlencode(substr($query, 1)) . '/search/'
        : 'search/?q=' . rawurlencode($query);
    return 'https://api.digikala.com/fresh/v1/' . $path;
}

/** One bounded HTTPS GET. No credentials, location, redirect, retry, or cookies. */
function sp_pilot_http(string $url): array {
    $body = '';
    $oversize = false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'SoodpazPriceBot/2.0 (+https://soodpaz.com)',
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Accept-Language: fa-IR'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$oversize): int {
            if (strlen($body) + strlen($chunk) > SP_PILOT_MAX_BYTES) {
                $oversize = true;
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    curl_close($ch);
    return [
        'http_code' => $code,
        'body' => $body,
        'error' => $oversize ? 'response_too_large' : ($ok === false ? 'curl_' . $errno : null),
    ];
}

/**
 * Transport injectable for offline tests, which never count as retailer evidence.
 * All output is an internal diagnostic, not a proposal/publication.
 */
function sp_pilot_run(callable $get, bool $live = false): array {
    $adapter = new SP_Digikala_Fresh_Adapter();
    $report = [
        'source' => 'digikala_fresh',
        'mode' => $live ? 'live_probe' : 'offline_test',
        'release_gate' => 'manual_verification_required',
        'currency_basis' => 'Adapter assumes IRR; independently verify against same store and product.',
        'started_at' => gmdate(DATE_ATOM),
        'attempted' => 0,
        'valid_responses' => 0,
        'ingredients_with_candidates' => 0,
        'independently_verified_ingredients' => 0,
        'total_ingredients' => count(SP_PILOT_KEYS),
        'ingredients' => [],
    ];
    $stop = false;
    foreach (SP_PILOT_KEYS as $key) {
        $url = sp_pilot_url($key);
        $row = ['key' => $key, 'endpoint' => $url, 'status' => 'not_attempted'];
        if (!$stop) {
            $report['attempted']++;
            $response = $get($url);
            $body = $response['body'];
            $row['observed_at'] = gmdate(DATE_ATOM);
            $row['http_code'] = $response['http_code'];
            $row['response_bytes'] = strlen($body);
            $row['response_sha256'] = hash('sha256', $body);
            $error = $response['error'];
            if (strlen($body) > SP_PILOT_MAX_BYTES) {
                $error = 'response_too_large';
            }
            if ($error !== null || $response['http_code'] !== 200) {
                $row['status'] = $error ?? 'http_' . $response['http_code'];
                $stop = true; // no retry or continued requests after endpoint failure
            } else {
                $data = json_decode($body, true);
                $products = $data['data']['products'] ?? null;
                if (($data['status'] ?? null) !== 200 || !is_array($products) || !array_is_list($products) || count($products) > 250) {
                    $row['status'] = 'unrecognized_response';
                    $stop = true;
                } else {
                    $report['valid_responses']++;
                    // Supply actual receipt time only; NEVER infer a city or stock.
                    try {
                        $adapted = $adapter->adapt_products($key, $products, ['observed_at' => $row['observed_at']]);
                    } catch (Throwable $e) {
                        $row['status'] = 'adapter_error';
                        $report['ingredients'][] = $row;
                        $stop = true;
                        continue;
                    }
                    $row['counts'] = $adapted['counts'];
                    $row['status'] = $adapted['counts']['available'] > 0 ? 'candidates_need_review' : 'no_candidates';
                    $row['observations'] = $adapted['observations'];
                    $row['audits'] = $adapted['audits'];
                    $row['rejections'] = $adapted['rejected'];
                    $row['price_unverified_events'] = $adapted['invalidation_events'];
                    $brands = [];
                    foreach ($adapted['observations'] as $obs) {
                        if ($obs['available'] && !$obs['needs_review'] && $obs['brand_id'] !== '') {
                            $brands[$obs['brand_id']] = $obs['brand_name'];
                        }
                    }
                    $row['candidate_brands'] = $brands;
                    if ($adapted['counts']['available'] > 0) {
                        $report['ingredients_with_candidates']++;
                    }
                }
            }
        }
        $report['ingredients'][] = $row;
        if ($live && !$stop && count($report['ingredients']) < count(SP_PILOT_KEYS)) {
            sleep(1);
        }
    }
    $report['finished_at'] = gmdate(DATE_ATOM);
    return $report;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc !== 2 || $argv[1] !== '--live') {
        fwrite(STDERR, "Usage: php tools/retail-price-pilot.php --live > retail-pilot.json\n");
        exit(1);
    }
    if (!extension_loaded('curl')) {
        fwrite(STDERR, "PHP ext-curl is required; no network request was issued.\n");
        exit(1);
    }
    $report = sp_pilot_run('sp_pilot_http', true);
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    // A structured report alone does not pass A2; nonzero also flags an incomplete probe.
    exit($report['valid_responses'] === count(SP_PILOT_KEYS) && $report['ingredients_with_candidates'] === count(SP_PILOT_KEYS) ? 0 : 2);
}
