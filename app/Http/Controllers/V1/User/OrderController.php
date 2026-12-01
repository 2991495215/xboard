<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\OrderSave;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\CouponService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PlanService;
use App\Services\UserService;
use App\Support\PricingCurrency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'status' => 'nullable|integer|in:0,1,2,3',
        ]);
        $orders = Order::with('plan')
            ->where('user_id', $request->user()->id)
            ->when($request->input('status') !== null, function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->orderBy('created_at', 'DESC')
            ->get();

        return $this->success(OrderResource::collection($orders));
    }

    public function detail(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string',
        ]);
        $order = Order::with(['payment', 'plan'])
            ->where('user_id', $request->user()->id)
            ->where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist or has been paid')]);
        }
        $order['try_out_plan_id'] = (int) admin_setting('try_out_plan_id');
        if (!$order->plan) {
            return $this->fail([400, __('Subscription plan does not exist')]);
        }
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::whereIn('id', $order->surplus_order_ids)->get();
        }
        return $this->success(OrderResource::make($order));
    }

    public function save(OrderSave $request)
    {
        $request->validate([
            'plan_id' => 'required|exists:App\Models\Plan,id',
            'period' => 'required|string',
            'pricing_currency' => 'required_with:quoted_amount|string|in:USD,CNY',
            'quoted_amount' => 'required_with:pricing_currency|integer|min:0'
        ]);

        $user = User::findOrFail($request->user()->id);
        $userService = app(UserService::class);

        if ($userService->isNotCompleteOrderByUserId($user->id)) {
            throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
        }

        $plan = Plan::findOrFail($request->input('plan_id'));
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $request->input('period'));

        $order = OrderService::createFromRequest(
            $user,
            $plan,
            $request->input('period'),
            $request->input('coupon_code'),
            $request->input('pricing_currency'),
            $request->has('quoted_amount') ? $request->integer('quoted_amount') : null
        );

        return $this->success($order->trade_no);
    }

    protected function applyCoupon(Order $order, string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $order->coupon_id = $couponService->getId();
    }

    protected function handleUserBalance(Order $order, User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $order->total_amount;

        if ($remainingBalance > 0) {
            if (!$userService->addBalance($order->user_id, -$order->total_amount)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $order->balance_amount = $order->total_amount;
            $order->total_amount = 0;
        } else {
            if (!$userService->addBalance($order->user_id, -$user->balance)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $order->balance_amount = $user->balance;
            $order->total_amount = $order->total_amount - $user->balance;
        }
    }

    public function checkout(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string',
            'method' => 'nullable|integer',
            'charge_amount' => 'required_with:charge_currency|integer|min:1',
            'charge_currency' => 'required_with:charge_amount|string|in:USD,CNY',
        ]);
        [$order, $payment] = DB::transaction(function () use ($request) {
            $payment = $request->filled('method') ? Payment::lockForUpdate()->find($request->integer('method')) : null;
            $order = Order::where('trade_no', $request->input('trade_no'))
                ->where('user_id', $request->user()->id)
                ->where('status', Order::STATUS_PENDING)
                ->lockForUpdate()->first();
            if (!$order) {
                throw new ApiException(__('Order does not exist or has been paid'));
            }
            if ($order->total_amount <= 0) {
                return [$order, null];
            }
            if (!$payment || !$payment->enable || PaymentService::settlementCurrency($payment) === null) {
                throw new ApiException(__('Payment method is not available'));
            }
            if ($order->checkout_started_at) {
                if ((int) $order->payment_id !== (int) $payment->id) {
                    throw new ApiException(__('This order already has a payment link. Continue with the selected payment method.'), 409);
                }
                if ($order->checkout_started_at + Order::CHECKOUT_LIFETIME <= time()) {
                    throw new ApiException(__('The payment link has expired. If you already paid, contact support.'), 409);
                }
            }
            $quote = $order->checkout_started_at ? $order->getAttributes() : PaymentService::snapshot($order, $payment);
            if ($request->filled('charge_currency') && ($request->input('charge_currency') !== $quote['checkout_currency']
                || $request->integer('charge_amount') !== (int) $quote['checkout_amount'])) {
                throw new ApiException(__('The payment amount has changed. Review the updated amount and try again.'), 409);
            }
            if (!$order->checkout_started_at) {
                $order->forceFill($quote + [
                    'payment_id' => $payment->id,
                    'checkout_started_at' => time(),
                ])->saveOrFail();
            }
            return [$order, new PaymentService($payment->payment, $payment->id)];
        });

        if ($payment === null) {
            if (!(new OrderService($order))->paid($order->trade_no)) {
                return $this->fail([400, __('Payment failed')]);
            }
            return response(['type' => -1, 'data' => true]);
        }

        $result = $payment->pay([
            'trade_no' => $order->trade_no,
            'total_amount' => $order->checkout_amount,
            'currency' => $order->checkout_currency,
            'checkout_started_at' => $order->checkout_started_at,
            'user_id' => $order->user_id,
            'stripe_token' => $request->input('token'),
        ]);
        if (Order::whereKey($order->id)->where('status', Order::STATUS_CANCELLED)->exists()) {
            throw new ApiException(__('This order has been cancelled.'), 409);
        }
        return response([
            'type' => $result['type'],
            'data' => $result['data'],
            'checkout_hold_remaining' => $order->checkoutHoldRemaining(),
        ]);
    }

    public function check(Request $request)
    {
        $tradeNo = $request->input('trade_no');
        $order = Order::where('trade_no', $tradeNo)
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        return $this->success($order->status);
    }

    public function getPaymentMethod(Request $request)
    {
        $request->validate(['trade_no' => 'nullable|string']);
        $order = null;
        if ($request->filled('trade_no')) {
            $order = Order::where('trade_no', $request->input('trade_no'))
                ->where('user_id', $request->user()->id)->firstOrFail();
            if ((int) $order->status !== Order::STATUS_PENDING || $order->total_amount <= 0) {
                return $this->success([]);
            }
        }
        $methods = Payment::where('enable', 1)
            ->when($order?->checkout_started_at, fn ($query) => $query->whereKey($order->payment_id))
            ->orderBy('sort')->get()->map(function (Payment $method) use ($order) {
                $currency = PaymentService::settlementCurrency($method);
                if ($currency === null) {
                    return null;
                }
                $data = $method->only(['id', 'name', 'payment', 'icon', 'handling_fee_fixed', 'handling_fee_percent']);
                if ($order !== null) {
                    $quote = $order->checkout_started_at ? $order->getAttributes() : PaymentService::snapshot($order, $method);
                    $data['charge_amount'] = (int) $quote['checkout_amount'];
                    $data['charge_currency'] = $quote['checkout_currency'];
                    $data['charge_symbol'] = PricingCurrency::SYMBOLS[$data['charge_currency']];
                    $data['display_fee'] = PricingCurrency::convert((int) $quote['handling_amount'], $order->ledger_currency, $order->pricing_currency);
                }
                return $data;
            })->filter()->values();

        return $this->success($methods);
    }

    public function cancel(Request $request)
    {
        if (empty($request->input('trade_no'))) {
            return $this->fail([422, __('Invalid parameter')]);
        }
        $order = Order::where('trade_no', $request->input('trade_no'))
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        if ($order->status !== 0) {
            return $this->fail([400, __('You can only cancel pending orders')]);
        }
        $orderService = new OrderService($order);
        if (!$orderService->cancel()) {
            $current = $order->fresh();
            if (!$current || $current->status !== Order::STATUS_PENDING) {
                return $this->fail([400, __('You can only cancel pending orders')]);
            }
            $remaining = $current->checkoutHoldRemaining();
            if ($remaining > 0) {
                return $this->fail([409, __('An active payment may still settle. If you already paid, contact support.')], [
                    'checkout_hold_remaining' => $remaining,
                ]);
            }
            return $this->fail([409, __('Unable to cancel this order. Please try again.')]);
        }
        return $this->success(true);
    }
}
