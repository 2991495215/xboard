<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PaymentMonitor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Plugin\HookManager;

class PaymentController extends Controller
{
    public function notify($method, $uuid, Request $request)
    {
        HookManager::call('payment.notify.before', [$method, $uuid, $request]);
        $stage = '渠道匹配';
        try {
            $paymentService = $this->callbackService($method, $uuid, $request);
            $stage = '支付核验';
            $verify = $paymentService->notify($request->input());
            if (!$verify) {
                PaymentMonitor::callbackFailure($method, $request, $stage);
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            $stage = '订单处理';
            if (!$this->handle($verify['trade_no'], $verify['callback_no'], $paymentService->paymentId())) {
                PaymentMonitor::callbackFailure($method, $request, $stage);
                return $this->fail([400, 'handle error']);
            }
            HookManager::call('payment.notify.verified', $verify);
            return (isset($verify['custom_result']) ? $verify['custom_result'] : 'success');
        } catch (\Exception $e) {
            PaymentMonitor::callbackFailure($method, $request, $stage);
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }

    private function callbackService(string $method, string $uuid, Request $request): PaymentService
    {
        $service = new PaymentService($method, null, $uuid);
        if ($method !== 'Waffo') {
            return $service;
        }

        // One store webhook serves multiple currencies. The raw order number is
        // only a routing hint. The selected plugin must still verify the signed body.
        $tradeNo = $request->json('data.orderMerchantExternalId');
        if (!is_string($tradeNo) || $tradeNo === '' || strlen($tradeNo) > 64) {
            return $service;
        }

        $paymentId = Order::where('trade_no', $tradeNo)->value('payment_id');
        if (!$paymentId || (int) $paymentId === $service->paymentId()) {
            return $service;
        }

        $channels = Payment::where('payment', 'Waffo')
            ->whereIn('id', [$service->paymentId(), $paymentId])->get()->keyBy('id');
        $token = $channels->get($service->paymentId())?->config['bridge_token'] ?? '';
        $target = $channels->get($paymentId)?->config['bridge_token'] ?? '';
        if ($token === '' || !hash_equals($token, $target)) {
            return $service;
        }

        return new PaymentService($method, $paymentId);
    }

    private function handle(string $tradeNo, string $callbackNo, int $paymentId): bool
    {
        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            return false;
        }
        return (new OrderService($order))->paid($callbackNo, $paymentId);
    }
}
