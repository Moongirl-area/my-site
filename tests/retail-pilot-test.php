<?php
/** Standalone offline tests. All payloads below are synthetic. */
declare(strict_types=1);
require_once __DIR__ . '/../tools/retail-price-pilot.php';

$n = 0;
function check(bool $valid, string $message): void {
    global $n;
    if (!$valid) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
    $n++;
}
function payload(array $products): array {
    return ['http_code' => 200, 'error' => null, 'body' => json_encode(['status' => 200, 'data' => ['products' => $products]], JSON_THROW_ON_ERROR)];
}
$egg = [
    'id' => 12345,
    'title_fa' => 'تخم مرغ تازه کاله بسته ۱۲ عددی',
    'status' => 'marketable',
    'brand' => ['code' => 'kalleh', 'title_fa' => 'کاله'],
    'data_layer' => ['category' => '[FF,لبنیات]', 'brand' => 'کاله'],
    'default_variant' => ['id' => 98765, 'status' => 'marketable', 'price' => [
        'rrp_price' => 5000000, 'selling_price' => 3600000, 'discount_percent' => 28,
    ]],
];
$unknown = $egg;
$unknown['id'] = 12346;
unset($unknown['default_variant']['price']['rrp_price']);
$out = $egg;
$out['id'] = 12347;
$out['status'] = 'out_of_stock';
$seen = [];
$report = sp_pilot_run(static function ($url) use (&$seen, $egg, $unknown, $out) {
    $seen[] = $url;
    return payload(count($seen) === 1 ? [$egg, $unknown, $out] : []);
});
check(count($seen) === 12 && count(array_unique($seen)) === 12, 'exactly twelve fixed queries');
check($seen[0] === 'https://api.digikala.com/fresh/v1/categories/birds-aggs/search/', 'actual category endpoint');
check($seen[1] === 'https://api.digikala.com/fresh/v1/search/?q=' . rawurlencode('شیر'), 'actual search endpoint');
check($report['mode'] === 'offline_test' && $report['independently_verified_ingredients'] === 0, 'fixtures cannot count as real');
check($report['valid_responses'] === 12 && $report['ingredients_with_candidates'] === 1, 'coverage denominators');
$row = $report['ingredients'][0];
check($row['counts'] === ['total' => 3, 'available' => 1, 'unavailable' => 1, 'rejected' => 1], 'available, unavailable and rejected distinguished');
check($row['observations'][0]['package_price'] === 500000.0, 'regular price, once converted from IRR');
check(abs($row['observations'][0]['unit_price'] - 500000 / 12) < 1e-8, 'package count conversion');
check($row['audits'][0]['price_evidence']['selling_price_rial'] === 3600000, 'discounted price is audit only');
check($row['audits'][0]['location']['verified'] === false, 'unknown geography is not fabricated');
check($row['rejections'][0]['reason'] === 'missing_regular_price', 'missing RRP rejected');
check($row['observations'][1]['available'] === false && $row['observations'][1]['unit_price'] === null, 'out of stock cannot supply price');
check($report['ingredients'][1]['status'] === 'no_candidates', 'empty response creates no proposal');
check($row['candidate_brands']['kalleh'] === 'کاله', 'verified candidate brand extracted');
check(strlen($row['response_sha256']) === 64 && !empty($row['observed_at']), 'evidence hash and receipt time');

foreach ([
    ['http_code' => 0, 'error' => 'curl_28', 'body' => ''],
    ['http_code' => 403, 'error' => null, 'body' => 'denied'],
    ['http_code' => 429, 'error' => null, 'body' => 'rate limit'],
    ['http_code' => 307, 'error' => null, 'body' => 'redirect'],
    ['http_code' => 200, 'error' => null, 'body' => '<html>login</html>'],
    ['http_code' => 200, 'error' => null, 'body' => str_repeat('x', SP_PILOT_MAX_BYTES + 1)],
] as $failure) {
    $calls = 0;
    $r = sp_pilot_run(static function () use (&$calls, $failure) {
        $calls++;
        return $failure;
    });
    check($calls === 1 && $r['attempted'] === 1 && $r['valid_responses'] === 0, 'stop on failed or unrecognized response');
    check($r['ingredients'][11]['status'] === 'not_attempted' && $r['ingredients_with_candidates'] === 0, 'no invented coverage after failure');
}
echo "PASS: $n checks (offline synthetic only)\n";
