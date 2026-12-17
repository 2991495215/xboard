<?php
use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentMonitor;
use App\Services\OrderService;
use App\Services\PaymentService;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (getenv('RECONCILE_MODE') === 'gate') {
    if (!PaymentMonitor::due()) exit(10);
    PaymentMonitor::begin();
    exit(0);
}
$apply = getenv('RECONCILE_MODE') === 'apply';
$alerts = [];
function alertAdmin(string $message): void {
    global $alerts;
    $alerts[$message] = true;
}
function checkPayment(string $provider, array $p, bool $apply): string {
    $trade = $p['trade'] ?? null;
    $order = is_string($trade) && $trade !== '' ? Order::where('trade_no', $trade)->first() : null;
    if (!$order) {
        alertAdmin($provider . ' 存在找不到本地订单的付款，请核对商户后台');
        return 'unmatched';
    }
    $label = $provider . ' #' . $order->id;
    $channel = Payment::find($order->payment_id);
    $callback = $p['callback'] ?? '';
    $valid = $p['valid'] && $channel?->payment === $provider
        && PaymentService::settlementCurrency($channel) === $p['currency'] && is_string($callback) && $callback !== ''
        && PaymentService::matchesCheckout($order, $channel->id, $p['currency'], $p['amount']);
    if ($provider === 'Waffo') {
        $valid = $valid && $p['buyer'] === 'xboard:' . $order->user_id && !empty($p['product'])
            && $p['product'] === ($channel->config['product_id'] ?? null);
    }
    if (!$valid || Order::where('callback_no', $callback)->where('id', '<>', $order->id)->exists()) {
        alertAdmin($label . ' 付款信息不符或存在退款、争议，请人工核对');
        return 'review';
    }
    $recovered = false;
    if ($order->status === Order::STATUS_PENDING && !$order->paid_at && !$order->callback_no) {
        if (!$apply) return 'would-open';
        // paid() locks and rechecks order status and channel, then dispatches the normal opening job.
        $recovered = DB::transaction(function () use ($order, $callback, $channel, $p) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            if ($locked->status !== Order::STATUS_PENDING || $locked->paid_at || $locked->callback_no
                || $locked->user_id !== $order->user_id || $locked->trade_no !== $order->trade_no
                || !PaymentService::matchesCheckout($locked, $channel->id, $p['currency'], $p['amount'])) return;
            return (new OrderService($locked))->paid($callback, $channel->id);
        });
        $order->refresh();
    }
    if ($order->status === Order::STATUS_CANCELLED) {
        alertAdmin($label . ' 已收款但订单已取消，请核对后处理');
        return 'cancelled';
    }
    if ($order->callback_no !== $callback || !in_array($order->status, [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED], true)) {
        alertAdmin($label . ' 已收款但开通状态或流水异常');
        return 'review';
    }
    if ($recovered) {
        PaymentMonitor::notify($label . ' 已核实付款并自动补发。');
        return 'recovered';
    }
    return 'matched';
}

$counts = [];
try {
    $rows = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($rows)) throw new RuntimeException();
    foreach ($rows as $row) $counts[] = checkPayment('Waffo', $row, $apply);
} catch (Throwable $e) {
    alertAdmin('Waffo 对账失败，请检查支付桥和订单接口');
}
try {
    $channel = Payment::where('payment', 'Cryptomus')->sole();
    $service = new PaymentService('Cryptomus', $channel->id);
    // Reuse the installed plugin's authenticated read client without exposing a new HTTP endpoint.
    $plugin = (new ReflectionProperty($service, 'payment'))->getValue($service);
    $post = new ReflectionMethod($plugin, 'post');
    $cursor = null;
    do {
        $args = ['limit'=>100, 'date_from'=>gmdate('Y-m-d H:i:s', time()-72*3600)];
        if ($cursor) $args['cursor'] = $cursor;
        $page = $post->invoke($plugin, '/payment/list', $args)['result'];
        if (!is_array($page['items'])) throw new RuntimeException();
        foreach ($page['items'] as $i) {
            if (!in_array($i['status'], ['paid','paid_over'], true)) {
                if ((float)($i['payment_amount'] ?? 0) > 0 && $i['is_final']) alertAdmin('Cryptomus 存在未正常结算的入账，请核对商户后台');
                continue;
            }
            $valid = preg_match('/\A(\d{1,12})(?:\.(\d{1,2})0*)?\z/', $i['amount'], $parts);
            $counts[] = checkPayment('Cryptomus', [
                'valid'=>$valid && $i['is_final'] === true, 'currency'=>$i['currency'],
                'amount'=>(int)($parts[1] ?? 0)*100 + (int)str_pad($parts[2] ?? '', 2, '0'),
                'trade'=>$i['order_id'], 'callback'=>$i['uuid'],
            ], $apply);
        }
        $cursor = $page['paginate']['nextCursor'] ?? null;
    } while ($cursor);
} catch (Throwable $e) {
    alertAdmin('Cryptomus 对账失败，请检查支付接口');
}
foreach (Order::where('status', Order::STATUS_PROCESSING)->where('updated_at','<',time()-600)->pluck('id') as $id) {
    alertAdmin('订单 #' . $id . ' 开通超过 10 分钟');
}
echo json_encode(['apply'=>$apply,'results'=>array_count_values($counts),'alerts'=>array_keys($alerts)], JSON_UNESCAPED_UNICODE), PHP_EOL;
if (!$apply) exit(0);
PaymentMonitor::finish($counts, array_keys($alerts));
if (!$alerts) exit(0);
$pending = [];
foreach (array_keys($alerts) as $message) {
    $key = 'payment-alert:' . hash('sha256', $message);
    if (!Cache::has($key)) $pending[$key] = $message;
}
if (!$pending) exit(0);
PaymentMonitor::notify(implode("\n", $pending));
foreach ($pending as $key=>$message) Cache::put($key, true, 21600);
