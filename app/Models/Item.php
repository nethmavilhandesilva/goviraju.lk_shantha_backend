<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $fillable = ['no', 'type', 'pack_cost', 'pack_due','bag_real_price', 'deduct_one_kg'];

    protected $casts = ['deduct_one_kg' => 'boolean'];

    /**
     * Net weight of a NEW sales line: the bags are taken off, and 1 kg more when the item is
     * ticked in the item list (never below 0). Must match netWeightOf() in the frontend's SalesEntry.jsx.
     */
    public function netWeight(float $grossWeight, int $packs): float
    {
        $net = $grossWeight - (float) ($this->bag_real_price ?? 0) * $packs;

        return $this->deduct_one_kg && $net > 0 ? max(round($net - 1, 3), 0) : $net;
    }
}