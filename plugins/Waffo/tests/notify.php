<?php
// Run with PHP CLI; no database, network request or payment is performed.
namespace App\Contracts { interface PaymentInterface {} }
namespace App\Exceptions { class ApiException extends \RuntimeException {} }
namespace App\Services\Plugin {
    class AbstractPlugin {
        private array $config = [];
        public function setConfig(array $config): void { $this->config = $config; }
        public function getConfig($key, $default = null) { return $this->config[$key] ?? $default; }
    }
}
namespace App\Models {
    class Order {
        public static ?self $record;
        public int $user_id = 1;
        public ?int $checkout_started_at = 1;
        public function __construct(public int $payment_id, public string $checkout_currency, public int $checkout_amount) {}
        public static function where($key, $value): self { return new self(0, '', 0); }
        public function first(): ?object { return self::$record; }
    }
}
namespace Plugin\Waffo {
    function curl_init($url) { return true; }
    function curl_setopt_array($curl, $options) { $GLOBALS['bridge_request'] = json_decode($options[CURLOPT_POSTFIELDS], true); }
    function curl_exec($curl) { return json_encode($GLOBALS['bridge_response']); }
    function curl_error($curl) { return ''; }
    function curl_getinfo($curl, $option) { return 200; }
    function curl_close($curl) {}
}
namespace {
    function admin_setting($key, $default) { return 'USD'; }
    function request() { return new class {
        public function getContent() { return '{}'; }
        public function header($key, $default) { return 'test'; }
    }; }
    require dirname(__DIR__, 3) . '/app/Services/PaymentService.php';
    require dirname(__DIR__) . '/Plugin.php';
    $plugin = new \Plugin\Waffo\Plugin();
    $plugin->setConfig(['id' => 6, 'currency' => 'CNY', 'bridge_token' => 'test', 'product_id' => 'PROD_cny']);
    \App\Models\Order::$record = new \App\Models\Order(6, 'CNY', 588);
    $valid = ['paid' => true, 'trade_no' => 'trade', 'callback_no' => 'payment', 'user_id' => '1', 'currency' => 'CNY', 'amount_cents' => 588];
    $order = ['trade_no' => 'trade', 'user_id' => 1, 'return_url' => 'https://example.com', 'total_amount' => 588, 'currency' => 'CNY', 'lifetime' => 900];
    $GLOBALS['bridge_response'] = ['checkout_url' => 'https://example.com'];
    $plugin->pay($order);
    if ($GLOBALS['bridge_request']['total_amount'] !== 588 || $GLOBALS['bridge_request']['currency'] !== 'CNY') throw new \RuntimeException('CNY checkout amount failed');
    $GLOBALS['bridge_response'] = $valid;
    if (($plugin->notify([])['trade_no'] ?? null) !== 'trade') throw new \RuntimeException('Valid payment rejected');
    foreach ([ ['paid' => false], ['user_id' => '2'], ['currency' => 'USD'], ['amount_cents' => 1200], ['amount_cents' => '588'], ['trade_no' => ''], ['callback_no' => ''] ] as $change) {
        $GLOBALS['bridge_response'] = array_replace($valid, $change);
        if ($plugin->notify([]) !== false) throw new \RuntimeException('Invalid payment accepted');
    }
    $GLOBALS['bridge_response'] = $valid;
    \App\Models\Order::$record->payment_id = 1;
    if ($plugin->notify([]) !== false) throw new \RuntimeException('Wrong payment method accepted');
    \App\Models\Order::$record = null;
    if ($plugin->notify([]) !== false) throw new \RuntimeException('Unknown order accepted');
    $plugin->setConfig(['id' => 7, 'bridge_token' => 'test', 'currency' => 'USD', 'product_id' => 'PROD_usd', 'fixed_amount_cents' => 999]);
    \App\Models\Order::$record = new \App\Models\Order(7, 'USD', 1000);
    $GLOBALS['bridge_response'] = ['checkout_url' => 'https://example.com'];
    $plugin->pay(array_replace($order, ['currency' => 'USD', 'total_amount' => 1000]));
    if ($GLOBALS['bridge_request']['total_amount'] !== 1000 || $GLOBALS['bridge_request']['currency'] !== 'USD') throw new \RuntimeException('USD checkout amount incorrect');
    $GLOBALS['bridge_response'] = array_replace($valid, ['currency' => 'USD', 'amount_cents' => 999]);
    if ($plugin->notify([]) !== false) throw new \RuntimeException('Obsolete fixed USD amount accepted');
    $GLOBALS['bridge_response']['amount_cents'] = 1000;
    if (($plugin->notify([])['trade_no'] ?? null) !== 'trade') throw new \RuntimeException('Valid USD payment rejected');
    echo "Waffo notification checks passed", PHP_EOL;
}
