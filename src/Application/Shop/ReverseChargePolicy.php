<?php

declare(strict_types=1);

namespace ValeApp\Application\Shop;

use ValeApp\Domain\Shop\ValueObject\VatNumber;
use ValeApp\Domain\Shop\ValueObject\VatValidation;

/**
 * Reverse charge applies to a validated VAT number on a cross-border supply
 * between two EU member states. Domestic B2B sales keep the local VAT, and so
 * do goods that stay in the shop's country: the number of a foreign company
 * alone does not move them across a border.
 */
final class ReverseChargePolicy
{
    public function applies(
        VatValidation $validation,
        string $shopCountry,
        string $customerCountry,
        ?string $vatCountry = null,
        ?string $deliveryCountry = null,
    ): bool {
        $shopCountry     = VatNumber::normalizeCountry($shopCountry);
        $customerCountry = VatNumber::normalizeCountry($customerCountry);

        return $validation->isValid()
            && VatNumber::isEuCountry($shopCountry)
            && VatNumber::isEuCountry($customerCountry)
            && $shopCountry !== $customerCountry
            && ($vatCountry === null || VatNumber::normalizeCountry($vatCountry) === $customerCountry)
            && ($deliveryCountry === null || $this->isDeliveredAbroad($shopCountry, $deliveryCountry));
    }

    private function isDeliveredAbroad(string $shopCountry, string $deliveryCountry): bool
    {
        $deliveryCountry = VatNumber::normalizeCountry($deliveryCountry);

        return $deliveryCountry !== $shopCountry && VatNumber::isEuCountry($deliveryCountry);
    }
}
