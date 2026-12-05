<?php

use App\Models\Commission;
use App\Support\DefaultCommissions;

// Both edges of every band in the desktop system, plus prices just past each edge
dataset('commission prices', [
    [0, 0.0], [0.99, 0.0],
    [1, 0.5], [9.5, 0.5],
    [9.51, 1.0], [19.5, 1.0],
    [19.51, 1.5], [29.5, 1.5],
    [29.51, 2.0], [44, 2.0],
    [44.01, 2.5], [59, 2.5],
    [59.5, 3.0], [79, 3.0],
    [79.5, 4.0], [99, 4.0],
    [99.5, 5.0], [124, 5.0],
    [124.5, 6.0], [149, 6.0],
    [149.5, 7.5], [199, 7.5],
    [199.5, 10.0], [249, 10.0],
    [249.5, 12.5], [299, 12.5],
    [299.5, 15.0], [300, 15.0], [349, 15.0],
    [349.5, 17.5], [399, 17.5],
    [399.5, 20.0], [449, 20.0],
    [449.5, 22.5], [500, 22.5],
    [500.01, 25.0], [530, 25.0], [749, 25.0],
    [749.5, 35.0], [999, 35.0],
    [999.01, 50.0], [1000, 50.0], [5000, 50.0],
]);

it('uses the desktop commission bands', function (float $price, float $expected) {
    expect(DefaultCommissions::forPrice($price))->toBe($expected);
})->with('commission prices');

// An item and supplier with no rules in the commissions table get the fixed bands
it('uses the fixed bands when the commissions table has no rule for the item or supplier', function (float $price, float $expected) {
    expect(Commission::amountFor('ANY-ITEM', 'ANY-SUPPLIER', $price))->toBe($expected);
})->with('commission prices');
