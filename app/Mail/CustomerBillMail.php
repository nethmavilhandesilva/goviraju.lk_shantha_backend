<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Copy of a printed customer or supplier (farmer) bill. The attachment is the exact HTML document that was sent
 * to the printer, so it opens looking the same as the printed bill (Sinhala text included).
 */
class CustomerBillMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $billNo,
        public string $customerCode,
        public string $customerName,
        public float $billTotal,
        public string $billHtml,
        public string $printedAt,
        public string $kind = 'customer', // 'customer' or 'supplier'
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->label()} {$this->billNo} - {$this->customerCode}",
        );
    }

    public function content(): Content
    {
        return new Content(htmlString: sprintf(
            '<p>%s <b>%s</b> was printed.</p>'
            . '<p>%s: <b>%s</b> %s<br>Total: <b>Rs. %s</b><br>Printed: %s</p>'
            . '<p>The bill is attached (open it in a browser to see or print it exactly as printed).</p>',
            e($this->label()),
            e($this->billNo),
            $this->kind === 'supplier' ? 'Supplier' : 'Customer',
            e($this->customerCode),
            e($this->customerName),
            number_format($this->billTotal, 2),
            e($this->printedAt),
        ));
    }

    private function label(): string
    {
        return $this->kind === 'supplier' ? 'Supplier bill' : 'Customer bill';
    }

    public function attachments(): array
    {
        $prefix = $this->kind === 'supplier' ? 'supplier-bill' : 'bill';
        $file = preg_replace('/[^A-Za-z0-9_-]/', '_', "{$prefix}-{$this->billNo}-{$this->customerCode}") . '.html';

        return [
            Attachment::fromData(fn () => $this->billHtml, $file)->withMime('text/html'),
        ];
    }
}
