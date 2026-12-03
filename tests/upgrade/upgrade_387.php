<?php
declare(strict_types=1);

use App\Model\Commodity;
use App\Model\Config;
use App\Model\Order;
use App\Model\User;
use App\Model\UserCommodity;
use App\Util\Context;
use App\Util\Merchant;
use App\Util\PayConfig;
use App\Util\Promotion;
use App\Util\Sku;

$schema = $db->getSchemaBuilder();
check($schema->hasColumn('commodity', 'promote_ratio'), '3.8.7 promote ratio migration missing');
check($schema->hasColumn('user_category', 'premium_exempt'), '3.8.7 category exemption migration missing');
check($schema->hasColumn('user_commodity', 'premium_exempt'), '3.8.7 product exemption migration missing');
$capacity = (array)$db->selectOne('SELECT CHARACTER_MAXIMUM_LENGTH AS capacity FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', [$db->getTablePrefix().'pay', 'name']);
check((int)$capacity['capacity'] >= 64, '3.8.7 payment-name migration missing');

// Log structure and useful payment identifiers survive; secrets never do.
$logged = PayConfig::redact('sign=SECRET_SIGNATURE&key=SECRET_KEY&token=SECRET_TOKEN&secret=SECRET_CARD&money=12.34&out_trade_no=387123&email=alice@example.invalid');
foreach (['SECRET_SIGNATURE', 'SECRET_KEY', 'SECRET_TOKEN', 'SECRET_CARD', 'alice@example.invalid'] as $secret) {
    check(!str_contains($logged, $secret), 'Sensitive payment field leaked');
}
check(str_contains($logged, 'money=12.34') && str_contains($logged, 'out_trade_no=387123'), 'Payment log lost reconciliation identifiers');
check(PayConfig::logPath('../unsafe') === null, 'Unsafe payment log path accepted');
check(PayConfig::logPath('Epay') === BASE_PATH.'/runtime/log/pay/Epay.log', 'Payment logs still use public plugin directory');

foreach (['</script><script>alert(1)</script>', "line\nquote\"tag<", '0012'] as $value) {
    $encoded = _ready_get_value($value);
    check(!str_contains($encoded, '</script>'), 'Inline configuration can terminate its script');
    check(json_decode($encoded, true, 512, JSON_THROW_ON_ERROR) === $value, 'Inline string value changed type or content');
}
check(json_decode(_ready_get_value(12), true) === 12, 'Inline integer changed type');

// Boundary/cap rules are financial policy, not just display formatting.
foreach (['0', '5', '2.50', '100.00'] as $ratio) {
    check(Promotion::normalizeRatio($ratio) !== null, 'Valid commission ratio rejected');
}
foreach (['-1', '100.01', '1.001', '1e2', 'NaN'] as $ratio) {
    check(Promotion::normalizeRatio($ratio) === null, 'Invalid commission ratio accepted');
}
check(Promotion::commission('10.99', '2.50') === '0.27', 'Commission must truncate to cents');
check(Promotion::split('10.00', '100.00', '0.00', '95.00') === ['5.00', '0.00'], 'Commission exceeded known self-operated margin');
check(Promotion::split('10.00', '100.00', '8.00', '0.00') === ['0.00', '8.00'], 'Commission exhausted merchant rebate');
check(Promotion::split('5.00', '100.00', '8.00', '0.00') === ['5.00', '3.00'], 'Merchant commission split is inconsistent');
$commodity = new Commodity();
$commodity->setAttribute('promote_ratio', '0.00');
check(Promotion::ratioFor($commodity) === '0.00', 'Explicit zero commission was treated as inheritance');

$rules = ['shop' => ['premium' => 20, 'rounding' => 0], 'category' => [7 => ['premium' => 0, 'rounding' => 0, 'exempt' => true]]];
$custom = new UserCommodity();
$custom->forceFill(['premium' => 0, 'premium_exempt' => 1]);
check(UserCommodity::fromRule(UserCommodity::pick($rules, 0, 7, $custom)) === null, 'Explicit product exemption inherited a markup');
check(UserCommodity::fromRule(UserCommodity::pick($rules, 0, 7, null)) === null, 'Explicit category exemption inherited shop markup');
$custom->premium = 5;
check(UserCommodity::pick($rules, 0, 7, $custom)['source'] === UserCommodity::SOURCE_COMMODITY, 'Explicit positive product markup lost priority');

$oldSettings = [];
foreach (['business_state', 'promote_state', 'promote_mode', 'promote_trigger'] as $key) {
    $oldSettings[$key] = Config::cached($key);
}
$db->beginTransaction();
try {
    Context::set('_DB_CONFIG_business_state', '0');
    $merchant = new User();
    $merchant->forceFill(['id' => 900387, 'business_level' => 5]);
    $merchant->syncOriginal();
    Merchant::conceal($merchant);
    check(!$merchant->isDirty('business_level') && $merchant->business_level === null, 'Disabled merchant display could erase stored merchant level');
    $own = new Commodity(); $own->owner = 0;
    $thirdParty = new Commodity(); $thirdParty->owner = 123;
    check(Merchant::sells($own) && !Merchant::sells($thirdParty), 'Store switch did not distinguish primary and merchant inventory');

    Context::set('_DB_CONFIG_promote_mode', Promotion::MODE_RATIO);
    Context::set('_DB_CONFIG_promote_trigger', Promotion::TRIGGER_FIRST);
    $pending = new Order();
    $pending->forceFill(['id' => 900389, 'owner' => 900387, 'from' => 500, 'divide_amount' => 5, 'rebate' => 20, 'status' => 0]);
    $pending->syncOriginal();
    Promotion::settle($pending);
    check((float)$pending->divide_amount === 5.0, 'A genuinely first purchase lost its commission');
    $db->table('order')->insert(['trade_no' => '387000000000000001', 'owner' => 900387, 'amount' => 100,
        'commodity_id' => 1, 'card_num' => 1, 'pay_id' => 1, 'status' => 1, 'delivery_status' => 1,
        'create_time' => '2026-12-03 10:00:00', 'pay_time' => '2026-12-03 10:00:00',
        'create_ip' => '127.0.0.1', 'create_device' => 0, 'contact' => 'upgrade-fixture', 'widget' => '[]']);
    Promotion::settle($pending);
    check((float)$pending->divide_amount === 0.0 && (float)$pending->rebate === 25.0, 'Later payment retained first-order commission or lost merchant rebate');
    check(Promotion::hasPaidOrder(900387), 'Paid-order history was ignored for commission eligibility');

    $ids = [];
    foreach ([['active', 'S'], ['active', 'M'], ['removed', 'S'], ['active', 'XL']] as $index => [$race, $size]) {
        $ids[] = $db->table('card')->insertGetId(['commodity_id' => 1, 'secret' => 'upgrade-387-card-'.$index,
            'status' => 0, 'race' => $race, 'sku' => json_encode(['size' => $size]), 'create_time' => date('Y-m-d H:i:s')]);
    }
    $query = App\Model\Card::query()->whereIn('id', $ids)->where('status', 0);
    Sku::whereSellable($query, ['category' => ['active' => 0], 'sku' => ['size' => ['S' => 0, 'M' => 0]]]);
    check($query->count() === 2, 'Unavailable legacy SKU cards counted as sellable inventory');

    $controller = new App\Controller\Admin\Api\Pay();
    $method = new ReflectionMethod($controller, 'paymentSaveMap');
    $method->setAccessible(true);
    $payment = App\Model\Pay::query()->findOrFail(2);
    $longName = str_repeat('支付', 20);
    check($method->invoke($controller, ['name' => $longName], $payment, 64)['name'] === $longName, 'Long payment name rejected after migration');
    rejected(fn() => $method->invoke($controller, ['name' => $longName], $payment, 16), 'Long name accepted on an unmigrated database');
} finally {
    $db->rollBack();
    foreach ($oldSettings as $key => $value) {
        Context::set('_DB_CONFIG_'.$key, $value);
    }
}
echo "PASS 3.8.7 schema, redaction, inline-script safety, commission, markup exemptions and SKU inventory\n";
