<?php

namespace App\Http\Controllers;

use App\Models\Item;
use Illuminate\Http\Request;

class ItemController extends Controller
{
    public function index()
    {
        $items = Item::all();
        return response()->json($items);
    }

    public function store(Request $request)
    {
        $request->validate([
            'no'             => 'required',
            'type'           => 'required',
            'pack_cost'      => 'required|numeric',
            'pack_due'       => 'required|numeric',
            'bag_real_price' => 'required|numeric', // Added validation
        ]);

        $data = $request->all();
        $data['no'] = strtoupper($data['no']);

        $item = Item::create($data);

        return response()->json([
            'message' => 'Item added successfully!',
            'item' => $item
        ], 201);
    }

    public function show(Item $item)
    {
        return response()->json($item);
    }

    public function update(Request $request, Item $item)
    {
        $request->validate([
            'no'             => 'required',
            'type'           => 'required',
            'pack_cost'      => 'required|numeric',
            'pack_due'       => 'required|numeric',
            'bag_real_price' => 'required|numeric', // Added validation
        ]);

        $data = $request->all();
        $data['no'] = strtoupper($data['no']);

        $item->update($data);

        return response()->json([
            'message' => 'Item updated successfully!',
            'item' => $item
        ]);
    }

    /** Tick in the item list: take 1 kg off every new sales line of this item */
    public function setDeductOneKg(Request $request, Item $item)
    {
        $validated = $request->validate(['deduct_one_kg' => 'required|boolean']);
        $item->update($validated);

        return response()->json(['item' => $item]);
    }

    public function destroy(Item $item)
    {
        $item->delete();
        return response()->json(['message' => 'Item deleted successfully!']);
    }

    public function search($query)
    {
        $items = Item::where('no', 'LIKE', $query . '%')
                    ->orWhere('type', 'LIKE', $query . '%')
                    ->get();
        
        return response()->json($items);
    }
}