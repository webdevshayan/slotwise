<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /billing/checkout {plan} (contracts/api.md billing routes). Only
 * purchasable plans are accepted — plans carrying a configured price id in
 * config/slotwise.php (starter|pro; `none` has no price). Ownership is
 * already enforced by the route's role.owner middleware.
 */
final class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int|string, mixed>>
     */
    public function rules(): array
    {
        return [
            'plan' => ['required', 'string', Rule::in($this->purchasablePlans())],
        ];
    }

    public function plan(): string
    {
        $plan = $this->validated('plan');

        return is_string($plan) ? $plan : '';
    }

    /**
     * The price id for the validated plan (config contract: fixed constants
     * mirrored in Stripe price IDs — contracts/billing.md).
     */
    public function priceId(): string
    {
        $priceId = config('slotwise.billing.plans.'.$this->plan().'.price');

        return is_string($priceId) ? $priceId : '';
    }

    /**
     * @return list<string>
     */
    private function purchasablePlans(): array
    {
        $plans = config('slotwise.billing.plans');
        $plans = is_array($plans) ? $plans : [];
        $purchasable = [];

        foreach ($plans as $name => $settings) {
            if (is_string($name)
                && is_array($settings)
                && is_string($settings['price'] ?? null)
                && $settings['price'] !== '') {
                $purchasable[] = $name;
            }
        }

        return $purchasable;
    }
}
