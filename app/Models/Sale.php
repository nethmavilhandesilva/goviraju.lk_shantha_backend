<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    // If your table name is not "sales", uncomment and change this
    // protected $table = 'sales';

    // Columns you want to be mass assignable
    protected $fillable = [

        'customer_name',
        'id',
        'customer_code',
        'supplier_code',
        'code',
        'item_code',
        'item_name',
        'weight',
        'price_per_kg',
        'total',
        'packs',
        'bill_printed', // <-- ADD THIS
        'Processed', 
        'bill_no',
        'updated'   ,
        'is_printed', // <-- ADD THIS
        'CustomerBillEnteredOn',
        'FirstTimeBillPrintedOn',
        'BillChangedOn',
        'BillReprintAfterchanges',
        'UniqueCode',
        'PerKGPrice',
        'PerKGTotal',
        'SellingKGTotal',
        'Date',
        'ip_address',
        'given_amount',
        'commission_amount',
        'CustomerPackCost',
        'CustomerPackLabour',
        'SupplierWeight',
        'SupplierPricePerKg',
        'SupplierTotal',
        'SupplierPackCost',
        'SupplierPackLabour',
        'profit',
        'supplier_bill_printed',
        'supplier_bill_no',
        'breakdown_history',
        'bag_real_weight',
        'credit_transaction',
        'loan_amount',
        'loan_taken',
        'Kuliya',
        'extra_pack_cost',
    ];

    /**
     * Billing screen tick: 1 kg less for EACH pack, and the pack cost is Rs. 100 for EACH pack INSTEAD of the item's own
     * (same numbers as in the frontend's SalesEntry.jsx). extra_pack_cost holds the 100 on ticked lines, else 0.
     */
    public const TICK_KG = 1;
    public const TICK_PACK_COST = 100;

    /** A price of 1 per kg is not a real price: customer and supplier bills with such a line are not printed. */
    public const BLOCKED_PRINT_PRICE = 1;
    public const BLOCKED_PRINT_MESSAGE = 'මිල 1 ලෙස ඇති අයිතම මුද්‍රණය කළ නොහැක. කරුණාකර නිවැරදි මිල ඇතුළත් කරන්න.';

    /** Error response when any of these lines has the blocked price, else null. */
    public static function blockedPriceResponse(array $ids)
    {
        $items = self::whereIn('id', $ids)->where('price_per_kg', self::BLOCKED_PRINT_PRICE)->pluck('item_name')->unique()->implode(', ');
        return $items === '' ? null : response()->json([
            'status' => 'error',
            'message' => self::BLOCKED_PRINT_MESSAGE . ' (' . $items . ')',
        ], 422);
    }

    protected $casts = [
    'breakdown_history' => 'array',
     ];

    // If you're using timestamps (created_at and updated_at), keep this
    public $timestamps = true;

    /** Columns that decide which commission rule applies to a sale. */
    public const COMMISSION_INPUTS = ['supplier_code', 'item_code', 'price_per_kg', 'weight'];

    protected static function booted(): void
    {
        // Whatever path changes the supplier, item or price of a sale (single edit,
        // bulk supplier change, farmer re-assignment on a supplier bill, ...), the
        // commission and the supplier-side figures that depend on it follow along.
        static::saving(function (Sale $sale) {
            if (!$sale->exists || $sale->isDirty(self::COMMISSION_INPUTS)) {
                $sale->applyCommission();
            }
        });
    }

    /**
     * Recompute commission_amount from the commission rules for this sale's
     * supplier, item and price, then the supplier price, supplier total and profit
     * that are derived from it. Does not save.
     */
    public function applyCommission(): static
    {
        $pricePerKg = (float) ($this->price_per_kg ?? 0);
        $commission = Commission::amountFor($this->item_code, $this->supplier_code, $pricePerKg);
        $supplierPricePerKg = abs($pricePerKg - $commission);
        $supplierTotal = (float) ($this->weight ?? 0) * $supplierPricePerKg;

        $this->commission_amount = $commission;
        $this->SupplierPricePerKg = $supplierPricePerKg;
        $this->SupplierTotal = $supplierTotal;
        // Profit is the commission earned: sale value (weight x price) minus what the farmer gets.
        // The bag charge in `total` is not profit.
        $this->profit = (float) ($this->weight ?? 0) * $pricePerKg - $supplierTotal;

        return $this;
    }

    /**
     * Re-apply commission to sales that were changed with a mass update (which
     * bypasses model events). Returns how many rows were saved.
     */
    public static function recalculateCommissionFor(array $ids): int
    {
        $count = 0;
        foreach (static::whereIn('id', $ids)->get() as $sale) {
            $sale->applyCommission();
            if ($sale->isDirty()) {
                $sale->save();
                $count++;
            }
        }
        return $count;
    }

    // Relationships (Optional)
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    
   public function item()
{
    return $this->belongsTo(Item::class, 'item_code', 'no');
}
// In Sale.php model
public function itemByNo()
{
    return $this->belongsTo(Item::class, 'item_code', 'no');
}
}
