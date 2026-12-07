<?php

/**
 * Invariant tests for the form-encoded (legacy) callback.
 *
 * Both callback formats are treated as notifications. The JSON callback reads
 * the order back with GET /merchants/orders/{id}; the form-encoded one carries
 * no order uuid, so the order is looked up by its orderId among this shop's own
 * project orders, and the shop acts only on what the API reports for it.
 *
 * The signature still has to verify, but it only shows the payload was produced
 * by SpectroCoin. Which order it describes, and what state that order is in,
 * comes from the API read with this shop's credentials.
 *
 * Standalone by design: CI runs it without Composer dependencies or a
 * WordPress bootstrap.
 *
 * Run:  php tests/check-legacy-callback-order.php
 */

define('ABSPATH', true);
require_once __DIR__ . '/../SCMerchantClient/Config.php';
require_once __DIR__ . '/../SCMerchantClient/Utils.php';
require_once __DIR__ . '/../SCMerchantClient/Http/OldOrderCallback.php';

use SpectroCoin\SCMerchantClient\Http\OldOrderCallback;
use SpectroCoin\SCMerchantClient\Utils;

const OWN_PROJECT   = '7f6c3c84-1b7e-4c55-9b7e-2a4f0c1d9e01';
const OTHER_PROJECT = '0d3e9a51-6a0b-4f1e-8c62-5b9a7e4c2f10';

class TestRunner
{
    private $failures = [];
    private $passed = 0;
    private $failed = 0;

    public function assertTrue($cond, $message)
    {
        if (!$cond) { $this->failures[] = $message; }
    }

    public function assertSame($expected, $actual, $message)
    {
        if ($expected !== $actual) {
            $this->failures[] = $message . ' (expected ' . var_export($expected, true)
                . ', got ' . var_export($actual, true) . ')';
        }
    }

    public function run($name, callable $test)
    {
        $this->failures = [];
        try { $test($this); }
        catch (\Throwable $e) { $this->failures[] = 'threw ' . get_class($e) . ': ' . $e->getMessage(); }
        if (empty($this->failures)) { $this->passed++; echo "  PASS  {$name}\n"; }
        else {
            $this->failed++;
            echo "  FAIL  {$name}\n";
            foreach ($this->failures as $f) { echo "          {$f}\n"; }
        }
    }

    public function summary()
    {
        echo "\n{$this->passed} passed, {$this->failed} failed\n";
        return $this->failed === 0 ? 0 : 1;
    }
}

/** A throwaway key pair standing in for SpectroCoin's callback signing key. */
function signingKey(): array
{
    static $key = null;
    if ($key === null) {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $private);
        $public = openssl_pkey_get_details($res)['key'];
        $path = tempnam(sys_get_temp_dir(), 'sc-pub');
        file_put_contents($path, $public);
        $key = [$private, $path];
    }
    return $key;
}

/**
 * Builds a correctly signed form-encoded callback. The signed string is built
 * from the same formatting the callback's getters apply.
 */
function signedCallback(array $overrides = []): OldOrderCallback
{
    [$private, $publicPath] = signingKey();
    $data = array_merge([
        'userId' => 'b3f1a2c4-0000-4000-8000-000000000001',
        'merchantApiId' => OWN_PROJECT,
        'merchantId' => '1387551',
        'apiId' => '105548',
        'orderId' => '42-a1b2c3',
        'payCurrency' => 'BTC',
        'payAmount' => '0.0015',
        'receiveCurrency' => 'EUR',
        'receiveAmount' => '100.0',
        'receivedAmount' => '0.0015',
        'description' => 'Order #42',
        'orderRequestId' => '987654',
        'status' => '3',
    ], $overrides);

    $signed = http_build_query([
        'merchantId' => $data['merchantId'],
        'apiId' => $data['apiId'],
        'orderId' => $data['orderId'],
        'payCurrency' => $data['payCurrency'],
        'payAmount' => Utils::formatCurrency($data['payAmount']),
        'receiveCurrency' => $data['receiveCurrency'],
        'receiveAmount' => Utils::formatCurrency($data['receiveAmount']),
        'receivedAmount' => Utils::formatCurrency($data['receivedAmount']),
        'description' => $data['description'],
        'orderRequestId' => $data['orderRequestId'],
        'status' => $data['status'],
    ]);
    openssl_sign($signed, $signature, $private, OPENSSL_ALGO_SHA1);
    $data['sign'] = base64_encode($signature);

    return new OldOrderCallback($data, $publicPath);
}

/** An order as GET /merchants/orders returns it (MerchantOrderDTO). */
function apiOrder(array $overrides = []): array
{
    return array_merge([
        'id' => 'c0ffee00-0000-4000-8000-000000000042',
        'merchantProjectId' => OWN_PROJECT,
        'orderId' => '42-a1b2c3',
        'status' => 'PAID',
        'payCurrencyCode' => 'BTC',
        'payAmount' => 0.0015,
        'receiveCurrencyCode' => 'EUR',
        'receiveAmount' => 100.0,
    ], $overrides);
}

$gatewaySource = file_get_contents(__DIR__ . '/../includes/SpectroCoinGateway.php');
$clientSource  = file_get_contents(__DIR__ . '/../SCMerchantClient/SCMerchantClient.php');
$utilsSource   = file_get_contents(__DIR__ . '/../SCMerchantClient/Utils.php');

/** The body of the form-encoded branch of callback(). */
function legacyBranch(string $source): string
{
    $start = strpos($source, '$this->initCallbackFromPost()');
    $end = strpos($source, 'OrderStatus::normalize(', (int) $start);
    return ($start === false || $end === false) ? '' : substr($source, $start, $end - $start);
}

$t = new TestRunner();
echo "SpectroCoin WooCommerce — form-encoded callback order lookup\n\n";

$t->run('the signing harness produces a callback that verifies', function ($t) {
    $t->assertTrue(signedCallback() instanceof OldOrderCallback, 'a correctly signed callback must be accepted');
});

$t->run('the callback can select its order from an API order list', function ($t) {
    $t->assertTrue(method_exists(OldOrderCallback::class, 'selectOwnOrder'),
        'OldOrderCallback::selectOwnOrder() must exist');
});

$t->run('the matching order in this project is selected', function ($t) {
    $order = signedCallback()->selectOwnOrder([apiOrder()], OWN_PROJECT);
    $t->assertSame('c0ffee00-0000-4000-8000-000000000042', $order['id'] ?? null, 'the own-project order must be returned');
});

$t->run('no order in this project means no match', function ($t) {
    $t->assertSame(null, signedCallback()->selectOwnOrder([], OWN_PROJECT), 'an empty list must not match');
});

$t->run('an order reported for another project is never selected', function ($t) {
    $orders = [apiOrder(['merchantProjectId' => OTHER_PROJECT])];
    $t->assertSame(null, signedCallback()->selectOwnOrder($orders, OWN_PROJECT),
        'an order belonging to a different project must not match');
    $orders = [apiOrder(['merchantProjectId' => null])];
    $t->assertSame(null, signedCallback()->selectOwnOrder($orders, OWN_PROJECT),
        'an order with no project must not match');
});

$t->run('orderId must match exactly, not by substring', function ($t) {
    // The list endpoint searches by substring, so near misses come back too.
    foreach (['42-a1b2c3x', '142-a1b2c3', '42-A1B2C3', '42', ''] as $near) {
        $orders = [apiOrder(['orderId' => $near])];
        $t->assertSame(null, signedCallback()->selectOwnOrder($orders, OWN_PROJECT),
            "orderId '{$near}' must not match '42-a1b2c3'");
    }
});

$t->run('the API state is used, not the state in the callback', function ($t) {
    // Signed status 3 (PAID), while this project's order with that orderId is NEW.
    $order = signedCallback(['status' => '3'])->selectOwnOrder([apiOrder(['status' => 'NEW'])], OWN_PROJECT);
    $t->assertSame('NEW', $order['status'] ?? null, 'the order state must come from the API');
});

$t->run('several orders with one orderId are narrowed by the payment', function ($t) {
    $orders = [
        apiOrder(['id' => 'first', 'payCurrencyCode' => 'ETH', 'payAmount' => 0.04, 'status' => 'EXPIRED']),
        apiOrder(['id' => 'second', 'status' => 'PAID']),
    ];
    $order = signedCallback()->selectOwnOrder($orders, OWN_PROJECT);
    $t->assertSame('second', $order['id'] ?? null, 'the order paid in the callback currency and amount must be chosen');
});

$t->run('an ambiguous match selects nothing', function ($t) {
    $orders = [apiOrder(['id' => 'first']), apiOrder(['id' => 'second'])];
    $t->assertSame(null, signedCallback()->selectOwnOrder($orders, OWN_PROJECT),
        'two indistinguishable orders must not be guessed between');
});

$t->run('malformed list entries are ignored', function ($t) {
    $orders = ['junk', null, 42, ['orderId' => '42-a1b2c3'], apiOrder()];
    $order = signedCallback()->selectOwnOrder($orders, OWN_PROJECT);
    $t->assertSame('c0ffee00-0000-4000-8000-000000000042', $order['id'] ?? null, 'only well-formed own-project orders count');
});

$t->run('the client looks orders up in its own project', function ($t) use ($clientSource) {
    $t->assertTrue(strpos($clientSource, 'function findOrdersByOrderId(') !== false,
        'SCMerchantClient::findOrdersByOrderId() must exist');
    $t->assertTrue(strpos($clientSource, "'/merchants/orders'") !== false,
        'the lookup must use GET /merchants/orders');
    $t->assertTrue(strpos($clientSource, "'merchantProjectId' => \$this->project_id") !== false,
        'the lookup must be scoped to the configured project');
});

$t->run('the form-encoded branch acts on the looked-up order', function ($t) use ($gatewaySource) {
    $branch = legacyBranch($gatewaySource);
    $t->assertTrue($branch !== '', 'the form-encoded branch must be locatable');
    $t->assertTrue(strpos($branch, 'findOrdersByOrderId(') !== false,
        'the form-encoded branch must look the order up through the API');
    $t->assertTrue(strpos($branch, 'selectOwnOrder(') !== false,
        'the form-encoded branch must select the order from this project');
    foreach (['getStatus()', 'getReceiveAmount()', 'getReceiveCurrency()'] as $field) {
        $t->assertTrue(strpos($branch, $field) === false,
            "the form-encoded branch must not take {$field} from the callback");
    }
});

$t->run('order references use a cryptographic random source', function ($t) use ($utilsSource) {
    $start = strpos($utilsSource, 'function generateRandomStr(');
    $body = $start === false ? '' : substr($utilsSource, $start, 800);
    $t->assertTrue(strpos($body, 'random_bytes(') !== false, 'generateRandomStr() must use random_bytes()');
    $t->assertTrue(preg_match('/\brand\(/', $body) !== 1, 'generateRandomStr() must not use rand()');
    foreach ([1, 6, 13, 32] as $len) {
        $s = Utils::generateRandomStr($len);
        $t->assertSame($len, strlen($s), "generateRandomStr({$len}) length");
        $t->assertTrue(ctype_xdigit($s), "generateRandomStr({$len}) must stay hex, safe in an orderId");
    }
});

exit($t->summary());
