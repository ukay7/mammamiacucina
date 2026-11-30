<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\{CustomerStatements, ReceivableAging};
use Illuminate\Http\Request;

class CustomerStatementController extends Controller
{
    public function index(ReceivableAging $aging)
    {
        $rows = collect($aging->report()['rows'])->whereNotNull('customer_id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        return view('admin.accounting.statements', compact('rows'));
    }

    public function print(Request $request, CustomerStatements $builder, ReceivableAging $aging)
    {
        $data = $request->validate(['selection' => 'required|in:selected,all',
            'customers' => 'required_if:selection,selected|array', 'customers.*' => 'integer|min:1|distinct']);
        $ids = $data['selection'] === 'all'
            ? array_filter(array_column($aging->report()['rows'], 'customer_id'))
            : $data['customers'];
        $customers = Customer::whereIntegerInRaw('id', $ids)->orderByRaw("COALESCE(NULLIF(business_name, ''), name)")->orderBy('id')->get();
        $statements = array_filter($builder->build($customers), fn ($statement) => $statement['total'] > 0);
        if ($statements === []) {
            return back()->withErrors(['customers' => 'Select a customer with an outstanding invoice balance.']);
        }

        return response()->view('documents.customer-statement', ['statements' => $statements, 'bulk' => true]);
    }
}
