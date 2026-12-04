<?php

/*
|--------------------------------------------------------------------------
| Friendly Roman-Urdu validation messages (partial override)
|--------------------------------------------------------------------------
| Laravel loads this on top of its built-in English messages (framework path
| first, app path second, merged recursively — see FileLoader::loadPaths), so
| only the keys below change; everything else falls back to the English default.
| The goal: a limited-English shopkeeper sees "Maal (item) likhna zaroori hai."
| instead of "The lines.0.item id field is required."
*/

return [
    'required' => ':attribute likhna zaroori hai.',
    'required_with' => ':attribute likhna zaroori hai.',
    'numeric' => ':attribute number honi chahiye.',
    'integer' => ':attribute number honi chahiye.',
    'email' => 'Theek email likhein.',
    'date' => 'Theek tareekh likhein.',
    'in' => 'Chuna gaya ":attribute" theek nahi hai.',
    'exists' => 'Chuna gaya ":attribute" theek nahi hai.',
    'unique' => 'Yeh ":attribute" pehle se mojood hai.',
    'string' => ':attribute theek likhein.',
    'array' => ':attribute ki list theek nahi hai.',

    'gt' => [
        'numeric' => ':attribute sifar se zyada honi chahiye.',
    ],
    'min' => [
        'numeric' => ':attribute kam az kam :min honi chahiye.',
        'array' => 'Kam az kam :min cheez daalein.',
    ],
    'max' => [
        'string' => ':attribute :max akshar se zyada lamba nahi ho sakta.',
    ],

    /*
    | Friendly field names used inside the messages above.
    */
    'attributes' => [
        'customer_id' => 'Customer',
        'supplier_id' => 'Supplier',
        'party_id' => 'Customer/Supplier',
        'warehouse_id' => 'Godown',
        'account_id' => 'Cash/Bank khata',
        'employee_id' => 'Mulazim',
        'amount' => 'Raqam',
        'amount_received' => 'Paisa mila',
        'amount_paid' => 'Paisa diya',
        'quantity' => 'Tadaad',
        'rate' => 'Rate',
        'category' => 'Kharche ki qism',
        'expense_date' => 'Tareekh',
        'invoice_date' => 'Tareekh',
        'purchase_date' => 'Tareekh',
        'payment_date' => 'Tareekh',
        'pay_date' => 'Tareekh',
        'date' => 'Tareekh',
        'name' => 'Naam',
        'email' => 'Email',
        'phone' => 'Phone',
        'address' => 'Pata',
        'lines' => 'Maal ki list',
        'lines.*.item_id' => 'Maal (item)',
        'lines.*.quantity' => 'Tadaad',
        'lines.*.rate' => 'Rate',
        'reorder_level' => 'Kam ho to batao',
        'sale_price' => 'Bikri rate',
        'standard_cost' => 'Khareed rate',
        'role_id' => 'Role',
        'password' => 'Password',
        'code' => 'Code',
        'month' => 'Maheena',
        'paid_to' => 'Kis ko diya',
        'note' => 'Note',
        'memo' => 'Note',
    ],
];
