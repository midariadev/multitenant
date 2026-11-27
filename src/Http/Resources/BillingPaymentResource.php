<?php

namespace Midariadev\Multitenant\Http\Resources;

use Midariadev\Multitenant\Models\BillingPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A billing payment as the business sees it: what was charged, for which plan,
 * and where it stands. The amount is in whole units of the currency, as
 * stored. Nothing the provider said beyond the kind of payment method is
 * shown — never its raw answer, metadata, keys or card data.
 *
 * @mixin BillingPayment
 */
class BillingPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'reference' => $this->reference,
            'provider' => Str::headline($this->provider),
            'provider_payment_id' => $this->provider_payment_id,
            'payment_method' => $this->paymentMethod(),
            'plan' => $this->whenLoaded('plan', fn (): array => [
                'code' => $this->plan->code,
                'name' => $this->plan->name,
            ]),
            'interval' => $this->interval->value,
            'created_at' => $this->created_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            // Approved for a period another payment had already bought.
            'refund_due' => $this->isRefundDue(),
        ];
    }

    /**
     * The kind of method the provider reported (card, a wallet, a bank
     * transfer), and only when it looks like one: a short upper-case code,
     * never free text from the metadata.
     */
    private function paymentMethod(): ?string
    {
        $type = $this->metadata['payment_method_type'] ?? null;

        return is_string($type) && preg_match('/^[A-Z_]{2,40}$/', $type) === 1 ? $type : null;
    }
}
