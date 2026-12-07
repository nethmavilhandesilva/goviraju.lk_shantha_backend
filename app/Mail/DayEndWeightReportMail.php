<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DayEndWeightReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public $reportData;

    public function __construct(array $reportData)
    {
        $this->reportData = $reportData;
    }

    /** Recipients are set by the caller (Mail::to), from config('services.day_end_report.to'). */
    public function envelope(): Envelope
    {
        $date = $this->reportData['processLogDate'] ?? now()->toDateString();
        $verdict = $this->reportData['summary']['verdict'] ?? null;
        $sales = $this->reportData['summary']['today']['sales'] ?? null;

        $subject = "Day End Report {$date}";
        if ($verdict) {
            $subject .= " - {$verdict['emoji']} {$verdict['title']}";
        }
        if ($sales !== null) {
            $subject .= ' - Sales Rs ' . number_format((float) $sales, 2);
        }

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.day-end-report',
            with: ['reportData' => $this->reportData]
        );
    }

    /** Every sale line of the day as a CSV, so the full detail opens in Excel. */
    public function attachments(): array
    {
        $sales = $this->reportData['raw_sales'] ?? collect();
        if (count($sales) === 0) {
            return [];
        }

        $date = $this->reportData['processLogDate'] ?? now()->toDateString();

        return [
            Attachment::fromData(fn () => $this->salesCsv($sales), "sales-{$date}.csv")
                ->withMime('text/csv'),
        ];
    }

    private function salesCsv($sales): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel shows Sinhala names correctly

        fputcsv($out, [
            'Date', 'Bill No', 'Customer Code', 'Customer Name', 'Supplier Code', 'Code',
            'Item Code', 'Item Name', 'Weight (kg)', 'Price / kg', 'Packs', 'Total',
            'Given Amount', 'Credit', 'Commission', 'Supplier Total',
        ]);

        foreach ($sales as $s) {
            fputcsv($out, [
                $s->Date, $s->bill_no, $s->customer_code, $s->customer_name, $s->supplier_code, $s->code,
                $s->item_code, $s->item_name, $s->weight, $s->price_per_kg, $s->packs, $s->total,
                $s->given_amount, $s->credit_transaction, $s->profit, $s->SupplierTotal,
            ]);
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
