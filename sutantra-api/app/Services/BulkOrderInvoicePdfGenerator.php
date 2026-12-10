<?php

namespace App\Services;

/**
 * Dedicated A4 invoice writer for Bulk Orders.
 *
 * The existing customer invoice generator is intentionally left untouched
 * (module isolation). This writer uses the same dependency-free approach:
 * standard Helvetica Type1 fonts and uncompressed content streams, so no new
 * Composer package, config value or database table is introduced.
 */
final class BulkOrderInvoicePdfGenerator
{
    private const PAGE_WIDTH = 595.28;
    private const PAGE_HEIGHT = 841.89;
    private const MARGIN = 42.0;
    private const BOTTOM_LIMIT = 90.0;

    private const GREEN = [0.10, 0.33, 0.24];
    private const INK = [0.10, 0.11, 0.10];
    private const MUTED = [0.36, 0.39, 0.36];
    private const LINE = [0.82, 0.85, 0.82];

    /** @var list<string> */
    private array $pages = [];

    private string $stream = '';

    private float $y = 0.0;

    /** @var array<string,mixed> */
    private array $invoice = [];

    /**
     * @param  array<string,mixed>  $invoice
     */
    public function generate(array $invoice): string
    {
        $this->invoice = $invoice;
        $this->pages = [];
        $this->stream = '';
        $this->startPage();

        $this->drawHeader();
        $this->drawParties();
        $this->drawItems();
        $this->drawTotals();
        $this->drawFooter();

        $this->endPage();

        return $this->buildDocument();
    }

    private function startPage(): void
    {
        $this->stream = '';
        $this->y = self::PAGE_HEIGHT - self::MARGIN;
    }

    private function endPage(): void
    {
        $this->pages[] = $this->stream;
        $this->stream = '';
    }

    private function ensureSpace(float $needed): void
    {
        if (($this->y - $needed) < self::BOTTOM_LIMIT) {
            $this->endPage();
            $this->startPage();
        }
    }

    private function drawHeader(): void
    {
        $seller = $this->invoice['seller'] ?? [];
        $right = self::PAGE_WIDTH - self::MARGIN;
        $top = self::PAGE_HEIGHT - self::MARGIN;

        $this->text(self::MARGIN, $top, strtoupper((string) ($seller['name'] ?? '')), 20, true, self::GREEN);
        $leftY = $top - 18;

        // Render the seller address on one line (as required) so it never
        // collides with the FSSAI line below. If an unusually long address
        // would overflow the left column, reduce font size slightly rather
        // than wrapping onto a second line.
        $addressLines = array_values(array_filter(
            array_map(
                static fn ($line): string => rtrim(trim((string) $line), ','),
                $seller['addressLines'] ?? []
            ),
            static fn (string $line): bool => $line !== ''
        ));
        $address = trim((string) preg_replace('/\s+/', ' ', implode(', ', $addressLines)));

        if ($address !== '') {
            $size = 9.0;
            // Keep a clear gap from the right-hand invoice metadata column.
            $maxWidth = $right - self::MARGIN - 190.0;

            while ($size > 5.0 && $this->textWidth($address, $size) > $maxWidth) {
                $size -= 0.25;
            }

            $leftY -= 12;
            $this->text(self::MARGIN, $leftY, $address, $size, false, self::INK);
        }

        // Keep clear vertical separation so FSSAI never overlaps the address.
        $leftY -= $address === '' ? 12 : 14;
        $this->text(self::MARGIN, $leftY, 'FSSAI Registration No: '.(string) ($seller['fssai'] ?? ''), 9, false, self::MUTED);
        $leftY -= 12;
        $this->text(self::MARGIN, $leftY, 'Udyam Registration No: '.(string) ($seller['udyam'] ?? ''), 9, false, self::MUTED);

        $phone = trim((string) ($seller['phone'] ?? ''));

        if ($phone !== '') {
            $leftY -= 12;
            $this->text(self::MARGIN, $leftY, 'Phone: '.$phone, 9, false, self::MUTED);
        }

        $this->textRight($right, $top, 'INVOICE', 18, true, self::INK);
        $rightY = $top - 22;
        $this->textRight($right, $rightY, 'Invoice No: '.(string) ($this->invoice['invoiceNumber'] ?? ''), 9, false, self::INK);
        $rightY -= 12;
        $this->textRight($right, $rightY, 'Invoice Date: '.(string) ($this->invoice['invoiceDate'] ?? ''), 9, false, self::INK);
        $rightY -= 12;
        $this->textRight($right, $rightY, 'Order Date: '.(string) ($this->invoice['orderDate'] ?? ''), 9, false, self::INK);

        $this->y = min($leftY, $rightY) - 14;
        $this->rule($this->y);
        $this->y -= 20;
    }

    private function drawParties(): void
    {
        $billTo = $this->invoice['billTo'] ?? [];
        $lines = $billTo['addressLines'] ?? [];

        $this->text(self::MARGIN, $this->y, 'BILLED TO', 8, true, self::MUTED);
        $this->y -= 15;
        $this->text(self::MARGIN, $this->y, (string) ($billTo['company'] ?? ''), 12, true, self::INK);
        $this->y -= 16;
        $this->text(self::MARGIN, $this->y, 'Billing Address:', 8, true, self::MUTED);
        $this->y -= 12;

        if ($lines === []) {
            $this->ensureSpace(14);
            $this->text(self::MARGIN, $this->y, '-', 9, false, self::MUTED);
            $this->y -= 12;
        } else {
            foreach ($lines as $line) {
                foreach ($this->wrap((string) $line, self::PAGE_WIDTH - (self::MARGIN * 2), 9) as $wrapped) {
                    $this->ensureSpace(14);
                    $this->text(self::MARGIN, $this->y, $wrapped, 9, false, self::INK);
                    $this->y -= 12;
                }
            }
        }

        $this->y -= 6;
        $this->rule($this->y);
        $this->y -= 18;
    }

    private function drawItems(): void
    {
        $right = self::PAGE_WIDTH - self::MARGIN;
        $colNo = self::MARGIN;
        $colDesc = self::MARGIN + 30;
        $colQty = $right - 150;
        $colRate = $right - 80;
        $colAmount = $right;
        $descWidth = $colQty - $colDesc - 12;

        $this->ensureSpace(48);

        $headerY = $this->y;
        $this->text($colNo, $headerY, 'S.NO', 8, true, self::MUTED);
        $this->text($colDesc, $headerY, 'ITEM DESCRIPTION', 8, true, self::MUTED);
        $this->textRight($colQty, $headerY, 'QTY', 8, true, self::MUTED);
        $this->textRight($colRate, $headerY, 'RATE', 8, true, self::MUTED);
        $this->textRight($colAmount, $headerY, 'AMOUNT', 8, true, self::MUTED);
        $this->y -= 9;
        $this->rule($this->y);
        $this->y -= 16;

        foreach (($this->invoice['items'] ?? []) as $item) {
            $lines = $this->wrap((string) ($item['description'] ?? ''), $descWidth, 9);
            $rowHeight = max(18.0, count($lines) * 12.0 + 6.0);

            $this->ensureSpace($rowHeight + 8);

            $rowTop = $this->y;
            $lineY = $rowTop;

            foreach ($lines as $line) {
                $this->text($colDesc, $lineY, $line, 9, false, self::INK);
                $lineY -= 12;
            }

            $this->text($colNo, $rowTop, (string) ($item['serial'] ?? ''), 9, false, self::MUTED);
            $this->textRight($colQty, $rowTop, (string) ($item['quantity'] ?? ''), 9, false, self::INK);
            $this->textRight($colRate, $rowTop, (string) ($item['rate'] ?? ''), 9, false, self::INK);
            $this->textRight($colAmount, $rowTop, (string) ($item['amount'] ?? ''), 9, false, self::INK);

            $this->y = $rowTop - $rowHeight;
            $this->rule($this->y, self::MARGIN, $right, 0.4, self::LINE);
            $this->y -= 14;
        }
    }

    private function drawTotals(): void
    {
        $right = self::PAGE_WIDTH - self::MARGIN;
        $labelX = $right - 130;
        $summary = $this->invoice['summary'] ?? [];

        $this->ensureSpace(96);
        $this->y -= 4;

        $rowY = $this->y;
        $this->textRight($labelX, $rowY, 'Item Subtotal', 9, false, self::MUTED);
        $this->textRight($right, $rowY, (string) ($summary['subtotal'] ?? ''), 9, false, self::INK);
        $rowY -= 17;

        $this->textRight($labelX, $rowY, 'Delivery Charges', 9, false, self::MUTED);
        $this->textRight($right, $rowY, (string) ($summary['deliveryCharges'] ?? ''), 9, false, self::INK);
        $rowY -= 11;

        $this->rule($rowY, $right - 210, $right);
        $rowY -= 17;

        $this->textRight($labelX, $rowY, 'GRAND TOTAL', 10, true, self::INK);
        $this->textRight($right, $rowY, (string) ($summary['grandTotal'] ?? ''), 11, true, self::GREEN);

        $this->y = $rowY - 24;
    }

    private function drawFooter(): void
    {
        $this->ensureSpace(46);
        $this->rule($this->y);
        $this->y -= 14;
        $this->text(self::MARGIN, $this->y, 'This is a computer-generated invoice.', 8, false, self::MUTED);
        $this->y -= 12;
        $this->text(self::MARGIN, $this->y, 'Thank you for your business.', 8, false, self::MUTED);
    }

    private function text(float $x, float $y, string $text, float $size, bool $bold = false, array $rgb = self::INK): void
    {
        if ($text === '') {
            return;
        }

        $font = $bold ? 'F2' : 'F1';

        $this->stream .= sprintf(
            "BT /%s %.2f Tf %.3f %.3f %.3f rg %.2f %.2f Td (%s) Tj ET\n",
            $font,
            $size,
            $rgb[0],
            $rgb[1],
            $rgb[2],
            $x,
            $y,
            $this->escape($text)
        );
    }

    private function textRight(float $right, float $y, string $text, float $size, bool $bold = false, array $rgb = self::INK): void
    {
        $this->text($right - $this->textWidth($text, $size, $bold), $y, $text, $size, $bold, $rgb);
    }

    private function rule(float $y, ?float $x1 = null, ?float $x2 = null, float $width = 0.6, array $rgb = self::LINE): void
    {
        $x1 ??= self::MARGIN;
        $x2 ??= self::PAGE_WIDTH - self::MARGIN;

        $this->stream .= sprintf(
            "%.3f %.3f %.3f RG %.2f w %.2f %.2f m %.2f %.2f l S\n",
            $rgb[0],
            $rgb[1],
            $rgb[2],
            $width,
            $x1,
            $y,
            $x2,
            $y
        );
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, float $maxWidth, float $size): array
    {
        $text = trim($this->ascii($text));

        if ($text === '') {
            return [''];
        }

        $words = preg_split('/\s+/', $text) ?: [];
        $lines = [];
        $line = '';

        foreach ($words as $word) {
            if ($this->textWidth($word, $size) > $maxWidth) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }

                foreach ($this->splitLongWord($word, $maxWidth, $size) as $chunk) {
                    $lines[] = $chunk;
                }

                continue;
            }

            $candidate = $line === '' ? $word : $line.' '.$word;

            if ($line === '' || $this->textWidth($candidate, $size) <= $maxWidth) {
                $line = $candidate;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * @return list<string>
     */
    private function splitLongWord(string $word, float $maxWidth, float $size): array
    {
        $chunks = [];
        $current = '';

        foreach (str_split($word) as $char) {
            $candidate = $current.$char;

            if ($current !== '' && $this->textWidth($candidate, $size) > $maxWidth) {
                $chunks[] = $current;
                $current = $char;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks === [] ? [''] : $chunks;
    }

    private function textWidth(string $text, float $size, bool $bold = false): float
    {
        $length = strlen($this->ascii($text));

        return $length * $size * ($bold ? 0.55 : 0.51);
    }

    private function escape(string $text): string
    {
        $text = $this->ascii($text);

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    private function ascii(string $value): string
    {
        $value = strtr($value, [
            '₹' => 'INR ',
            '–' => '-',
            '—' => '-',
            '‘' => "'",
            '’' => "'",
            '“' => '"',
            '”' => '"',
            '•' => '-',
            '×' => 'x',
            "\u{00A0}" => ' ',
        ]);

        return preg_replace('/[^\x20-\x7E\n]/', '', $value) ?? '';
    }

    private function buildDocument(): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $kids = [];
        $objectNumber = 5;

        foreach ($this->pages as $pageStream) {
            $pageObject = $objectNumber++;
            $contentObject = $objectNumber++;
            $kids[] = $pageObject.' 0 R';

            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] '
                .'/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> '
                .'/Contents '.$contentObject.' 0 R >>';

            $content = rtrim($pageStream, "\n")."\n";
            $objects[$contentObject] = '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream';
        }

        $objects[2] = '<< /Type /Pages /Count '.count($this->pages).' /Kids ['.implode(' ', $kids).'] >>';

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $max = (int) max(array_keys($objects));

        $pdf .= "xref\n0 ".($max + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i <= $max; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        $pdf .= 'trailer'."\n".'<< /Size '.($max + 1).' /Root 1 0 R >>'."\n";
        $pdf .= 'startxref'."\n".$xrefOffset."\n%%EOF";

        return $pdf;
    }
}
