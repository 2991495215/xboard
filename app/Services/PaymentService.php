<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Utils\Helper;
use App\Models\Payment;
use App\Models\Order;
use App\Support\PricingCurrency;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\HookManager;

class PaymentService
{
    public $method;
    protected $config;
    protected $payment;
    protected $pluginManager;
    protected ?string $configuredMethod = null;

    public function __construct($method, $id = NULL, $uuid = NULL)
    {
        $this->method = $method;
        $this->pluginManager = app(PluginManager::class);

        if ($method === 'temp') {
            return;
        }

        if ($id) {
            $paymentModel = Payment::find($id);
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }
        if ($uuid) {
            $paymentModel = Payment::where('uuid', $uuid)->first();
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }

        $this->config = [];
        if (isset($payment)) {
            $this->configuredMethod = $payment['payment'];
            $this->config = is_string($payment['config']) ? json_decode($payment['config'], true) : $payment['config'];
            if (!is_array($this->config)) {
                throw new ApiException('invalid payment config');
            }
            $this->config['enable'] = $payment['enable'];
            $this->config['id'] = $payment['id'];
            $this->config['uuid'] = $payment['uuid'];
            $this->config['notify_domain'] = $payment['notify_domain'] ?? '';
        }

        $paymentMethods = $this->getAvailablePaymentMethods();
        if (isset($paymentMethods[$this->method])) {
            $pluginCode = $paymentMethods[$this->method]['plugin_code'];
            $paymentPlugins = $this->pluginManager->getEnabledPaymentPlugins();
            foreach ($paymentPlugins as $plugin) {
                if ($plugin->getPluginCode() === $pluginCode) {
                    $this->payment = clone $plugin;
                    $this->payment->setConfig($this->config);
                    return;
                }
            }
        }

        throw new ApiException('payment method is unavailable');
    }

    public static function settlementCurrency(Payment $payment): ?string
    {
        if (!in_array($payment->payment, ['Waffo', 'Cryptomus'], true)) {
            return null;
        }
        $currency = strtoupper(trim((string) ($payment->config['currency'] ?? '')));
        return isset(PricingCurrency::SYMBOLS[$currency]) ? $currency : null;
    }

    public static function snapshot(Order $order, Payment $payment): array
    {
        $currency = self::settlementCurrency($payment);
        if ($currency === null) {
            throw new ApiException('Payment currency is not supported.');
        }
        $fee = max(0, (int) round($order->total_amount * $payment->handling_fee_percent / 100) + (int) $payment->handling_fee_fixed);
        return [
            'handling_amount' => $fee,
            'checkout_currency' => $currency,
            'checkout_amount' => PricingCurrency::convert($order->total_amount + $fee, $order->ledger_currency, $currency),
        ];
    }

    public static function matchesCheckout(Order $order, int $paymentId, string $currency, int $cents): bool
    {
        return $order->checkout_started_at !== null && $cents > 0
            && (int) $order->payment_id === $paymentId
            && $order->checkout_currency === $currency && $order->checkout_amount === $cents;
    }

    public function paymentId(): int
    {
        return (int) $this->config['id'];
    }

    public function notify($params)
    {
        // Forms may preview another plugin; callbacks must use the configured verifier.
        if ($this->configuredMethod !== $this->method) {
            throw new ApiException('payment method mismatch');
        }
        return $this->payment->notify($params);
    }

    public function pay($order)
    {
        // custom notify domain name
        $baseUrl = rtrim((string) admin_setting('app_url'), '/');
        if (!str_starts_with($baseUrl, 'https://') || !parse_url($baseUrl, PHP_URL_HOST)) {
            throw new ApiException('Configure an HTTPS site URL before enabling payment.');
        }
        $notifyUrl = $baseUrl . "/api/v1/guest/payment/notify/{$this->method}/{$this->config['uuid']}";
        if ($this->config['notify_domain']) {
            $parseUrl = parse_url($notifyUrl);
            $notifyUrl = $this->config['notify_domain'] . $parseUrl['path'];
        }

        $remaining = $order['checkout_started_at'] + Order::CHECKOUT_LIFETIME - time();
        if ($remaining <= 0) {
            throw new ApiException(__('The payment link has expired. If you already paid, contact support.'), 409);
        }

        return $this->payment->pay([
            'notify_url' => $notifyUrl,
            'return_url' => Helper::returnOrigin() . '/#/payment?trade_no=' . rawurlencode($order['trade_no']),
            'trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'currency' => $order['currency'],
            'lifetime' => max(Order::CHECKOUT_MIN_LIFETIME, $remaining),
            'user_id' => $order['user_id'],
            'stripe_token' => $order['stripe_token']
        ]);
    }

    public function form()
    {
        $form = $this->payment->form();
        $result = [];
        foreach ($form as $key => $field) {
            $result[$key] = [
                'type' => $field['type'],
                'label' => $field['label'] ?? '',
                'placeholder' => $field['placeholder'] ?? '',
                'description' => $field['description'] ?? '',
                'value' => $this->config[$key] ?? $field['default'] ?? '',
                'options' => $field['select_options'] ?? $field['options'] ?? []
            ];
        }
        return $result;
    }

    /**
     * 获取所有可用的支付方式
     */
    public function getAvailablePaymentMethods(): array
    {
        $methods = [];

        $methods = HookManager::filter('available_payment_methods', $methods);

        return $methods;
    }

    /**
     * 获取所有支付方式名称列表（用于管理后台）
     */
    public static function getAllPaymentMethodNames(): array
    {
        $pluginManager = app(PluginManager::class);
        $pluginManager->initializeEnabledPlugins();

        $instance = new self('temp');
        $methods = $instance->getAvailablePaymentMethods();

        return array_keys($methods);
    }
}
