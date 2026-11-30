<?php

namespace App\Services;

use Dompdf\{Dompdf, Options};

class CustomerStatementPdf
{
    public function render(array $statements): string
    {
        abort_unless(extension_loaded('gd'), 503, 'PHP GD must be enabled before rendering document logos.');

        $pdf = new Dompdf(new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'defaultMediaType' => 'print',
        ]));
        $pdf->loadHtml(view('documents.customer-statement', ['statements' => $statements])->render());
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
