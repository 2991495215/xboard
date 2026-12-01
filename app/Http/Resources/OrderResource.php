<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Services\PlanService;
use App\Support\PricingCurrency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currency = $this->pricing_currency;
        $display = [];
        foreach (['total_amount', 'balance_amount', 'discount_amount', 'surplus_amount', 'surplus_credit', 'refund_amount', 'handling_amount'] as $field) {
            $display[$field] = PricingCurrency::convert((int) $this->{$field}, $this->ledger_currency, $currency);
        }

        $holdRemaining = $this->checkoutHoldRemaining();

        return [
            ...parent::toArray($request),
            'currency' => $currency,
            'currency_symbol' => PricingCurrency::SYMBOLS[$currency],
            'display_amounts' => $display,
            'checkout_locked' => (bool) $this->checkout_started_at,
            'checkout_held' => $holdRemaining > 0,
            'checkout_hold_remaining' => $holdRemaining,
            'period' => PlanService::getLegacyPeriod((string)$this->period),
            'plan' => $this->whenLoaded('plan', fn() => PlanResource::make($this->plan)),
            'payment' => $this->whenLoaded('payment', fn() => $this->payment ? [
                'id' => $this->payment->id,
                'name' => $this->payment->name,
                'payment' => $this->payment->payment,
                'icon' => $this->payment->icon,
            ] : null),
        ];
    }
}
