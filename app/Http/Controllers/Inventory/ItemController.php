<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Item;
use App\Models\Uom;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ItemController extends Controller
{
    public function index(TenantManager $tenant): Response
    {
        $items = Item::query()
            ->with(['uom:id,code', 'inventoryAccount:id,code'])
            ->withSum('balances as qty', 'quantity')
            ->withSum('balances as stock_value', 'value')
            ->orderBy('code')
            ->get()
            ->map(fn (Item $i) => [
                'id' => $i->id,
                'code' => $i->code,
                'name' => $i->name,
                'type' => $i->type,
                'uom' => $i->uom?->code,
                'valuation' => $i->valuationMethod()->label(),
                'account' => $i->inventoryAccount?->code,
                'sale_price' => (float) $i->sale_price,
                'standard_cost' => (float) $i->standard_cost,
                'reorder_level' => (float) $i->reorder_level,
                'qty' => (float) $i->qty,
                'value' => (float) $i->stock_value,
                'is_active' => (bool) $i->is_active,
            ]);

        return Inertia::render('inventory/items', [
            'items' => $items,
            'uoms' => Uom::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'accounts' => Account::where('is_group', false)->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'type'])
                ->map(fn ($a) => ['id' => $a->id, 'code' => $a->code, 'label' => $a->code.' — '.$a->name, 'type' => $a->type]),
            'defaultValuation' => $tenant->get()?->default_valuation_method,
        ]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('items', 'code')->where('company_id', $tenant->id())],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['stock', 'raw_material', 'finished_good', 'consumable', 'service'])],
            'uom_id' => ['nullable', 'integer', Rule::exists('uoms', 'id')->where('company_id', $tenant->id())],
            'valuation_method' => ['nullable', Rule::in(['fifo', 'weighted_average'])],
            'inventory_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())],
            'income_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())],
            'cogs_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $tenant->id())],
            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'standard_cost' => ['nullable', 'numeric', 'min:0'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
        ]);

        // Derive usability flags from the item type so the new item shows up in the
        // right screens: everything but a service tracks stock, and items are both
        // purchasable and sellable by default.
        $validated['tracks_inventory'] = $validated['type'] !== 'service';
        $validated['is_purchasable'] = true;
        $validated['is_sellable'] = true;
        $validated['sale_price'] = $validated['sale_price'] ?? 0;
        $validated['standard_cost'] = $validated['standard_cost'] ?? 0;
        $validated['reorder_level'] = $validated['reorder_level'] ?? 0;

        Item::create($validated);

        return back()->with('success', "Naya maal {$validated['name']} ban gaya.");
    }

    /**
     * "Badlein" — name, rates, the low-stock level and active/band. Type, unit,
     * valuation method and GL accounts stay as created: changing them after
     * stock has moved would re-value or re-route posted history. standard_cost
     * is only the rate Nai Khareed pre-fills (it never values stock), so it may
     * change; the code never changes.
     */
    public function update(Request $request, Item $item): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'standard_cost' => ['nullable', 'numeric', 'min:0'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['required', 'boolean'],
        ]);
        foreach (['sale_price', 'standard_cost', 'reorder_level'] as $key) {
            $validated[$key] = $validated[$key] ?? 0;
        }

        $item->update($validated);

        return back()->with('success', "Maal {$item->name} ki maloomat save ho gayi.");
    }
}
