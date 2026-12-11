<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Item;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Support\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Global "Dhoondo" search — one box to find a customer, supplier, item, invoice
 * or bill by name/code/number and jump straight to it. Returns JSON for the
 * sidebar-header search dropdown. Uses LOWER(..) LIKE so it works on any DB.
 *
 * Fails closed: with no active company nothing is searched (the company scope
 * would be inert), and each kind of result is offered only when the user may
 * open the screen it links to.
 */
class SearchController extends Controller
{
    public function index(Request $request, TenantManager $tenant): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2 || ! $tenant->has()) {
            return response()->json(['results' => []]);
        }

        $user = $request->user();
        $can = fn (string $ability) => $user !== null && $user->can($ability);

        $needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($q)).'%';
        $match = fn ($query, array $cols) => $query->where(function ($w) use ($cols, $needle) {
            foreach ($cols as $col) {
                $w->orWhereRaw('LOWER('.$col.') LIKE ?', [$needle]);
            }
        });

        $results = [];

        if ($can('sales.order.manage')) {
            foreach ($match(Customer::query(), ['name', 'code'])->orderBy('name')->limit(6)->get(['id', 'code', 'name']) as $c) {
                $results[] = ['type' => 'Gahak', 'label' => $c->name, 'sub' => $c->code.' · Khata', 'href' => "/sales/customer-ledger/{$c->id}"];
            }
        }
        if ($can('purchase.order.manage')) {
            foreach ($match(Supplier::query(), ['name', 'code'])->orderBy('name')->limit(6)->get(['id', 'code', 'name']) as $s) {
                $results[] = ['type' => 'Supplier', 'label' => $s->name, 'sub' => $s->code.' · Khata', 'href' => "/purchase/supplier-ledger/{$s->id}"];
            }
        }
        if ($can('inventory.item.view')) {
            foreach ($match(Item::query(), ['name', 'code'])->orderBy('name')->limit(6)->get(['id', 'code', 'name']) as $i) {
                $results[] = ['type' => 'Maal', 'label' => $i->name, 'sub' => $i->code, 'href' => '/inventory/items'];
            }
        }
        if ($can('sales.invoice.post')) {
            foreach ($match(SalesInvoice::query(), ['number'])->orderByDesc('id')->limit(5)->get(['id', 'number']) as $inv) {
                $results[] = ['type' => 'Bikri Bill', 'label' => $inv->number, 'sub' => 'Bikri', 'href' => "/sales/invoices/{$inv->id}"];
            }
        }
        if ($can('purchase.bill.post')) {
            foreach ($match(PurchaseBill::query(), ['number', 'supplier_invoice_no'])->orderByDesc('id')->limit(5)->get(['id', 'number']) as $bill) {
                $results[] = ['type' => 'Khareed Bill', 'label' => $bill->number, 'sub' => 'Khareed', 'href' => "/purchase/bills/{$bill->id}"];
            }
        }

        return response()->json(['results' => $results]);
    }
}
