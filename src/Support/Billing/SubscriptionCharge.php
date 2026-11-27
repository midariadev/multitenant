<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Support\Billing;

use Midariadev\Multitenant\Billing\Data\CheckoutTax;
use Midariadev\Multitenant\Billing\Data\Currency;
use Midariadev\Multitenant\Billing\Enums\TaxType;
use Midariadev\Multitenant\Enums\ChargeTaxRegime;
use Midariadev\Multitenant\Models\Plan;

/**
 * The one place that works out what a business pays for a month of its plan:
 * `plans.monthly_price` is the price before taxes, and the taxes on it come
 * from the tax decision written in `billing.tax`, never from the browser.
 *
 * Everything is whole units of the currency in integers. The VAT rate is in
 * basis points (100 is 1 %), so no float ever touches an amount, and VAT
 * is rounded half up to a whole unit — `(base × rate + 5 000) ÷ 10 000` —
 * which, on prices that end in two zeros and a whole-percent rate, never has
 * anything to round.
 *
 * Until the decision is made (`unset`), or when it is written down wrong,
 * there is no quote and nothing can be charged.
 */
final class SubscriptionCharge
{
    private const BASIS_POINTS = 10_000;

    /**
     * @throws ChargeNotConfigured
     */
    public function quote(Plan $plan): ChargeQuote
    {
        $base = $plan->monthly_price;
        $currency = Currency::normalize($plan->currency);

        if ($base <= 0) {
            throw new ChargeNotConfigured("Plan [{$plan->code}] has no price to charge.");
        }

        [$regime, $rate, $version] = $this->decision();

        if ($regime === ChargeTaxRegime::Excluded) {
            return new ChargeQuote($base, [], $base, $currency, $regime, null, $version);
        }

        if ($base > intdiv(PHP_INT_MAX - self::BASIS_POINTS, self::BASIS_POINTS)) {
            throw new ChargeNotConfigured("Plan [{$plan->code}] costs more than its tax can be worked out on.");
        }

        $vat = intdiv($base * $rate + intdiv(self::BASIS_POINTS, 2), self::BASIS_POINTS);
        $taxes = $vat > 0 ? [new CheckoutTax(TaxType::Vat, $vat)] : [];

        return new ChargeQuote($base, $taxes, $base + $vat, $currency, $regime, $rate, $version);
    }

    /**
     * Whether a quote can be worked out at all.
     */
    public function isConfigured(): bool
    {
        try {
            $this->decision();

            return true;
        } catch (ChargeNotConfigured) {
            return false;
        }
    }

    /**
     * The tax decision, refused unless it is complete: a known regime other
     * than `unset`, a version naming the approval, and for VAT a whole rate
     * between one basis point and 100 % — none for an exclusion.
     *
     * @return array{0: ChargeTaxRegime, 1: int, 2: string}
     *
     * @throws ChargeNotConfigured
     */
    private function decision(): array
    {
        $regime = ChargeTaxRegime::tryFrom((string) config('multitenant-billing.tax.regime'));
        $rate = config('multitenant-billing.tax.vat_rate_basis_points');
        $version = config('multitenant-billing.tax.version');

        if ($regime === null || $regime === ChargeTaxRegime::Unset) {
            throw new ChargeNotConfigured('The tax treatment of subscriptions is not decided yet.');
        }

        if (! is_string($version) || trim($version) === '' || mb_strlen($version) > 64) {
            throw new ChargeNotConfigured('The tax decision does not say which approval it is, in at most 64 characters.');
        }

        if ($regime === ChargeTaxRegime::Excluded) {
            if ($rate !== null) {
                throw new ChargeNotConfigured('An exclusion from VAT cannot carry a VAT rate.');
            }

            return [$regime, 0, $version];
        }

        if (! is_int($rate) || $rate < 1 || $rate > self::BASIS_POINTS) {
            throw new ChargeNotConfigured('The VAT rate must be whole basis points between 1 and 10000.');
        }

        return [$regime, $rate, $version];
    }
}
