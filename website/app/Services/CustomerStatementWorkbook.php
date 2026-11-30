<?php

namespace App\Services;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerStatementWorkbook
{
    public function download(array $statements, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($statements) {
            $path = tempnam(sys_get_temp_dir(), 'mmc-statements-');
            if ($path === false) {
                throw new RuntimeException('Unable to create the customer statement workbook.');
            }

            try {
                $writer = new Writer;
                $writer->openToFile($path);
                $this->writeStatements($writer, $statements);
                $writer->close();
                readfile($path);
            } finally {
                unlink($path);
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function writeStatements(Writer $writer, array $statements): void
    {
        $headings = (new Style)->setFontBold()->setBackgroundColor('F7F0E6');
        $amount = (new Style)->setFormat('#,##0.00');
        $date = (new Style)->setFormat('yyyy-mm-dd');

        $invoices = $writer->getCurrentSheet();
        $this->configureSheet($invoices, 'Invoice Details', [38, 14, 16, 16, 16, 16, 24]);
        $writer->addRow(Row::fromValues(['Customer', 'Account #', 'Invoice #', 'Order #', 'Invoice date', 'Due date', 'Balance owing (CAD)'], $headings));

        foreach ($statements as $statement) {
            $customer = $statement['customer'];
            $name = trim((string) $customer->business_name) ?: (string) $customer->name;
            foreach ($statement['rows'] as $invoice) {
                $issued = DateTimeImmutable::createFromFormat('!d M Y', $invoice['issued'] ?? '') ?: null;
                $due = DateTimeImmutable::createFromFormat('!Y-m-d', $invoice['due'] ?? '') ?: null;
                $writer->addRow(new Row([
                    new StringCell($name, null), Cell::fromValue($customer->id),
                    new StringCell((string) $invoice['invoice'], null), new StringCell((string) $invoice['order'], null),
                    Cell::fromValue($issued, $date), Cell::fromValue($due, $date), Cell::fromValue($invoice['balance'] / 100, $amount),
                ]));
            }
        }
        if ($invoices->getWrittenRowCount() > 1) {
            $invoices->setAutoFilter(new AutoFilter(0, 1, 6, $invoices->getWrittenRowCount()));
        }

        $totals = $writer->addNewSheetAndMakeItCurrent();
        $this->configureSheet($totals, 'Customer Totals', [38, 14, 17, 24]);
        $writer->addRow(Row::fromValues(['Customer', 'Account #', 'Open invoices', 'Balance owing (CAD)'], $headings));

        $invoiceCount = 0;
        $balanceTotal = 0;
        foreach ($statements as $statement) {
            $customer = $statement['customer'];
            $name = trim((string) $customer->business_name) ?: (string) $customer->name;
            $count = count($statement['rows']);
            $writer->addRow(new Row([
                new StringCell($name, null), Cell::fromValue($customer->id), Cell::fromValue($count),
                Cell::fromValue($statement['total'] / 100, $amount),
            ]));
            $invoiceCount += $count;
            $balanceTotal += $statement['total'];
        }
        $writer->addRow(new Row([
            new StringCell('Grand total', $headings), Cell::fromValue(null, $headings), Cell::fromValue($invoiceCount, $headings),
            Cell::fromValue($balanceTotal / 100, (clone $headings)->setFormat('#,##0.00')),
        ]));
    }

    private function configureSheet(Sheet $sheet, string $name, array $widths): void
    {
        $sheet->setName($name)->setSheetView((new SheetView)->setFreezeRow(2));
        foreach ($widths as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }
    }
}
