<?php
// Standalone smoke test with a fake payment driver. No network or real orders.
use App\Services\PaymentService;
use App\Utils\Helper;
use Illuminate\Http\Request;

function admin_setting($key, $fallback = null) {
    return ['app_url'=>'https://primary.test/', 'routing_sites'=>['primary.test','alternate.test']][$key] ?? $fallback;
}
function request() { return $GLOBALS['browser']; }
require __DIR__ . '/../vendor/autoload.php';

$service = new class extends PaymentService {
    public function __construct() {
        $this->method = 'test';
        $this->config = ['uuid'=>'fixture','notify_domain'=>null];
        $this->payment = new class { public function pay($order) { return $order; } };
    }
};
foreach ([
    ['alternate.test', null, 'alternate.test'],
    ['internal.test', 'https://alternate.test', 'alternate.test'],
    ['internal.test', 'https://ALTERNATE.TEST', 'alternate.test'],
    ['unknown.test', null, 'primary.test'],
    ['alternate.test', 'https://alternate.test.invalid', 'primary.test'],
    ['alternate.test', 'https://alternate.test:8443', 'primary.test'],
    ['alternate.test', 'http://alternate.test', 'primary.test'],
    ['alternate.test', 'null', 'primary.test'],
] as [$host, $origin, $expected]) {
    $browser = Request::create('https://' . $host . '/api/v1/user/order/checkout', 'POST');
    if ($origin !== null) $browser->headers->set('Origin', $origin);
    $result = $service->pay(['checkout_started_at'=>time(), 'trade_no'=>'A&B', 'total_amount'=>100,
        'currency'=>'USD', 'user_id'=>0, 'stripe_token'=>null]);
    if ($result['return_url'] !== "https://$expected/#/payment?trade_no=A%26B" ||
        $result['notify_url'] !== 'https://primary.test/api/v1/guest/payment/notify/test/fixture' ||
        Helper::loginLink('fixture', 'a&b') !== "https://$expected/#/login?verify=fixture&redirect=a%26b") {
        throw new RuntimeException('Origin mismatch for ' . $host . ' ' . $origin);
    }
}
echo "Return origin checks passed.\n";
