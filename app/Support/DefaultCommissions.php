<?php

namespace App\Support;

/**
 * The commission bands (commission per kg by sale price per kg), copied from the
 * desktop system. These are the only commissions used; see Commission::amountFor.
 */
class DefaultCommissions
{
    /** Prices below this have no commission. */
    public const MIN_PRICE = 1.0;

    /**
     * [highest price in the band (inclusive), commission]. Each band starts just above
     * the previous one, so 9.50 is in the first band and 9.51 in the second.
     */
    public const BANDS = [
        [9.5,  0.50],
        [19.5, 1.00],
        [29.5, 1.50],
        [44,   2.00],
        [59,   2.50],
        [79,   3.00],
        [99,   4.00],
        [124,  5.00],
        [149,  6.00],
        [199,  7.50],
        [249,  10.00],
        [299,  12.50],
        [349,  15.00],
        [399,  17.50],
        [449,  20.00],
        [500,  22.50],
        [749,  25.00],
        [999,  35.00],
    ];

    /** Commission for any price above the last band. */
    public const ABOVE_ALL_BANDS = 50.00;

    /**
     * Commission per kg for a sale price.
     */
    public static function forPrice(float $pricePerKg): float
    {
        if ($pricePerKg < self::MIN_PRICE) {
            return 0.00;
        }

        foreach (self::BANDS as [$upTo, $amount]) {
            if ($pricePerKg <= $upTo) {
                return $amount;
            }
        }

        return self::ABOVE_ALL_BANDS;
    }
}
