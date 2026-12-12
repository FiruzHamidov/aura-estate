<?php

namespace App\Services;

use App\Models\Property;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Estimates remain separate from recorded receipts and never write deal amounts. */
final class PropertyReportCommission
{
    public function calculate(Property $property, array $currentRates): ?array
    {
        if ($property->offer_type === 'rent') return null;
        $closed = in_array($property->deal_status ?? $property->moderation_status, ['sold', 'sold_by_owner'], true);
        $saved = $property->sale_commission_policy;
        $saved = is_array($saved) ? $saved : json_decode($saved ?? 'null', true);
        $useSnapshot = $closed && is_array($saved) && is_numeric($saved['total_percent'] ?? null)
            && $saved['total_percent'] > 0 && $saved['total_percent'] <= 100;
        $rate = $useSnapshot ? $saved['total_percent'] : $currentRates['total_percent'];
        $actualPrice = $property->actual_sale_price;
        $useActualPrice = is_numeric($actualPrice) && $actualPrice > 0;
        $price = $useActualPrice ? $actualPrice : $property->price;
        $discount = $property->discount_price;
        if (! $useActualPrice && is_numeric($discount) && $discount > 0 && (! is_numeric($price) || $price <= 0 || $discount < $price)) $price = $discount;
        $expected = is_numeric($price) && $price > 0
            ? BigDecimal::of((string) $price)->multipliedBy((string) $rate)->dividedBy(100, 2, RoundingMode::HALF_UP)->toFloat()
            : null;
        return [
            'percent' => (float) $rate,
            'rate_source' => $useSnapshot ? 'deal' : 'settings',
            'price_basis' => $useActualPrice ? 'actual_sale' : 'listing',
            'expected_amount' => $expected,
            'expected_currency' => $useActualPrice ? ($property->actual_sale_currency ?? $property->currency) : $property->currency,
            'received_amount' => $property->received_commission_amount !== null ? (float) $property->received_commission_amount : null,
            'received_currency' => $property->received_commission_currency,
        ];
    }
}
