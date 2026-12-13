<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Warehouse;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WarehouseController extends Controller
{
    public function index(): Response
    {
        $warehouses = Warehouse::query()
            ->with('costCenter:id,name')
            ->orderBy('code')
            ->get()
            ->map(fn (Warehouse $w) => [
                'id' => $w->id,
                'code' => $w->code,
                'name' => $w->name,
                'type' => $w->type,
                'cost_center' => $w->costCenter?->name,
                'is_active' => $w->is_active,
            ]);

        return Inertia::render('inventory/warehouses', [
            'warehouses' => $warehouses,
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function store(Request $request, TenantManager $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('warehouses', 'code')->where('company_id', $tenant->id())],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['warehouse', 'transit', 'production', 'consignment'])],
            'cost_center_id' => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->where('company_id', $tenant->id())],
        ], [], ['code' => 'Code', 'name' => 'Naam', 'type' => 'Qism', 'cost_center_id' => 'Cost center']);

        // An agent's (consignment) godown keeps its stock on 1124 "Inventory on
        // Consignment" and a transit godown on 1140 "Goods in Transit", so the
        // balance sheet and the Consignment Stock page match the godowns.
        $validated['inventory_account_id'] = self::accountFor($validated['type']);

        Warehouse::create($validated);

        return back()->with('success', "Naya godown {$validated['name']} ban gaya.");
    }

    /** The GL account a godown of this type keeps its stock on (null = each maal's own). */
    public static function accountFor(string $type): ?int
    {
        $code = ['consignment' => '1124', 'transit' => '1140'][$type] ?? null;
        if (! $code) {
            return null;
        }

        $id = Account::where('code', $code)->where('is_group', false)->where('is_active', true)->value('id');

        return $id ? (int) $id : null;
    }
}
