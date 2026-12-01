<?php

namespace App\Models;

use App\Support\DefaultCommissions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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
     * Commission per kg for a sale price, from the fixed bands in
     * App\Support\DefaultCommissions.
     *
     * The commissions table is not used: the item and supplier make no difference.
     * They are still passed in so callers don't depend on how it is worked out.
     */
    public static function amountFor($itemCode, $supplierCode, $pricePerKg): float
    {
        return DefaultCommissions::forPrice((float) $pricePerKg);
    }
}
