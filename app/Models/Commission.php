<?php

namespace App\Models;

use App\Support\DefaultCommissions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class Commission extends Model
{
    use HasFactory;

    protected $fillable = [
        'item_code',
        'item_name',
        'starting_price',
        'end_price',
        'commission_amount',
        'supplier_code',
        'supplier_name',
        'type',
    ];

    /**
     * Commission per kg for a sale.
     *
     * The commissions table comes first:
     *   1. a rule for this item whose price range covers the price
     *   2. otherwise a rule for this supplier (rule with no item) whose price range covers the price
     *   3. the item or supplier has rules, but none covers the price: 0
     * Only when the table has no rule at all for this item or supplier are the fixed bands
     * in App\Support\DefaultCommissions used.
     */
    public static function amountFor($itemCode, $supplierCode, $pricePerKg): float
    {
        $price = (float) $pricePerKg;
        if ($price <= 0) {
            return 0.00;
        }

        $itemCode = trim((string) $itemCode);
        $supplierCode = trim((string) $supplierCode);
        $blank = fn ($column) => fn ($q) => $q->whereNull($column)->orWhere($column, '');

        $scopes = [];
        if ($itemCode !== '') {
            $scopes[] = fn ($q) => $q->where('item_code', $itemCode);
        }
        if ($supplierCode !== '') {
            $scopes[] = fn ($q) => $q->where('supplier_code', $supplierCode)->where($blank('item_code'));
        }

        try {
            $hasRules = false;
            foreach ($scopes as $scope) {
                $rules = static::query()->tap($scope)->get();
                if ($rules->isEmpty()) {
                    continue;
                }
                $hasRules = true;
                $rule = static::matchingRule($rules, $price);
                if ($rule) {
                    return (float) $rule->commission_amount;
                }
            }
            if ($hasRules) {
                return 0.00; // the table has this item/supplier, so the fixed bands are not used
            }
        } catch (\Throwable $e) {
            Log::warning('Commission table lookup failed, using the fixed bands: ' . $e->getMessage());
        }

        return DefaultCommissions::forPrice($price);
    }

    /**
     * The rule whose range covers the price; when ranges touch (e.g. 1-999 and 999-10000)
     * the one starting highest wins. Prices are stored as text, so they are compared as numbers.
     * A blank start means no lower limit; a blank, zero or reversed end means no upper limit.
     * The end is inclusive for whole rupees, so 1-999 also covers 999.50.
     */
    private static function matchingRule($rules, float $price): ?self
    {
        return $rules
            ->filter(function ($rule) use ($price) {
                $start = trim((string) $rule->starting_price);
                $end = trim((string) $rule->end_price);
                $startValue = $start === '' ? null : (float) $start;
                $endValue = $end === '' ? null : (float) $end;

                if ($startValue !== null && $price < $startValue) {
                    return false;
                }
                $openEnded = $endValue === null || $endValue <= 0 || ($startValue !== null && $endValue < $startValue);

                return $openEnded || floor($price) <= $endValue;
            })
            ->sortByDesc(fn ($rule) => (float) $rule->starting_price)
            ->first();
    }
}
