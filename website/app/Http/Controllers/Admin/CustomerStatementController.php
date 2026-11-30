<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\{CustomerStatementEmails, CustomerStatementPdf, CustomerStatements, CustomerStatementWorkbook, ReceivableAging};
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerStatementController extends Controller
{
    public function __construct(private CustomerStatements $builder, private ReceivableAging $aging) {}

    public function index()
    {
        $rows = collect($this->aging->report()['rows'])->whereNotNull('customer_id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        return view('admin.accounting.statements', compact('rows'));
    }

    public function print(Request $request)
    {
        return response()->view('documents.customer-statement', ['statements' => $this->selection($request), 'bulk' => true]);
    }

    public function export(Request $request, CustomerStatementPdf $pdf, CustomerStatementWorkbook $workbook, string $format)
    {
        $statements = $this->selection($request);
        $filename = 'customer-statements-'.BusinessTime::today()->toDateString();
        if ($format === 'xlsx') {
            return $workbook->download($statements, $filename.'.xlsx');
        }

        return response($pdf->render($statements), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function reviewEmail(Request $request, CustomerStatementEmails $emails)
    {
        $statements = $this->selection($request);
        $recipients = [];
        $example = null;
        foreach ($statements as &$statement) {
            $customer = $statement['customer'];
            $statement['recipient'] = $emails->recipient($customer);
            if ($statement['recipient'] !== null) {
                $recipients[$customer->id] = ['email' => $statement['recipient'], 'total' => $statement['total']];
                $example ??= $emails->message($statement);
            }
        }
        unset($statement);

        $token = (string) Str::uuid();
        $request->session()->put('statement_email_review', [
            'token' => $token, 'staff_id' => $request->user()->id,
            'recipients' => $recipients, 'expires' => now()->addMinutes(30)->getTimestamp(),
        ]);

        return view('admin.accounting.statement-email-review', compact('statements', 'recipients', 'example', 'token'));
    }

    public function email(Request $request, CustomerStatementEmails $emails)
    {
        $data = $request->validate(['token' => 'required|uuid']);
        $review = $request->session()->get('statement_email_review');
        if (! $review || $review['token'] !== $data['token'] || $review['staff_id'] !== $request->user()->id
            || $review['expires'] <= now()->getTimestamp()) {
            return redirect()->route('admin.accounting.statements.index')->withErrors(['customers' => 'Review the recipients again before sending statements.']);
        }

        $recipients = $review['recipients'];
        $queued = DB::transaction(function () use ($recipients, $emails, $data) {
            $count = 0;
            foreach ($this->outstanding(array_keys($recipients)) as $statement) {
                $customer = $statement['customer'];
                $reviewed = $recipients[$customer->id];
                if ($emails->recipient($customer) === $reviewed['email'] && $statement['total'] === $reviewed['total']) {
                    $emails->queue($statement, $data['token']);
                    $count++;
                }
            }

            return $count;
        });

        $request->session()->forget('statement_email_review');
        $skipped = count($recipients) - $queued;
        return redirect()->route('admin.accounting.statements.index')->with('status',
            $queued.' '.Str::plural('statement email', $queued).' queued.'
            .($skipped ? ' Skipped '.$skipped.' '.Str::plural('customer', $skipped).' whose balance or email address changed.' : ''));
    }

    private function selection(Request $request): array
    {
        $data = $request->validate(['selection' => 'required|in:selected,all',
            'customers' => 'required_if:selection,selected|array', 'customers.*' => 'integer|min:1|distinct']);
        $ids = $data['selection'] === 'all'
            ? array_filter(array_column($this->aging->report()['rows'], 'customer_id'))
            : $data['customers'];
        $statements = $this->outstanding($ids);
        if ($statements === []) {
            throw ValidationException::withMessages(['customers' => 'Select a customer with an outstanding invoice balance.']);
        }

        return $statements;
    }

    private function outstanding(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $customers = Customer::whereIntegerInRaw('id', $ids)->orderByRaw("COALESCE(NULLIF(business_name, ''), name)")->orderBy('id')->get();

        return array_values(array_filter($this->builder->build($customers), fn ($statement) => $statement['total'] > 0));
    }
}
