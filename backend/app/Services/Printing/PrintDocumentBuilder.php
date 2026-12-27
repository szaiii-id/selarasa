<?php

declare(strict_types=1);

namespace App\Services\Printing;

/**
 * Builds structured print documents (stored for Virtual Receipt Preview) and
 * renders them to ESC/POS bytes through {@see EscPosEncoder}.
 *
 * Every document has a `type`, `chars_per_line`, header/meta/items/rows
 * blocks and flags (`is_reprint`, `copy_number`, `open_drawer`). Reprints get
 * a banner on both top and bottom; only the first non-reprint cash receipt or
 * open-drawer job carries the ESC p cash-drawer pulse.
 */
final class PrintDocumentBuilder
{
    public function __construct(private readonly EscPosEncoder $encoder) {}

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function receipt(array $context): array
    {
        $outlet = $this->arrayValue($context, 'outlet');
        $order = $this->arrayValue($context, 'order');
        $width = $this->width($context);
        $isReprint = (bool) ($context['is_reprint'] ?? false);
        $copy = max(1, (int) ($context['copy_number'] ?? 1));

        $subtitle = [];
        $equal = $order['equal_split'] ?? null;

        if (is_array($equal) && isset($equal['index'], $equal['count'])) {
            $subtitle[] = 'BAGIAN '.(int) $equal['index'].'/'.(int) $equal['count'];
        }

        $header = $this->outletHeader($outlet);
        $meta = [
            ['label' => 'No', 'value' => (string) ($order['order_number'] ?? '-')],
            ['label' => 'Waktu', 'value' => (string) ($order['datetime'] ?? '-')],
            ['label' => 'Kasir', 'value' => (string) ($order['cashier'] ?? '-')],
            ['label' => 'Channel', 'value' => (string) ($order['channel_name'] ?? '-')],
        ];

        if (($order['table_label'] ?? null) !== null && $order['table_label'] !== '') {
            $meta[] = ['label' => 'Meja', 'value' => (string) $order['table_label']];
        }

        $items = [];

        foreach ($this->listValue($order, 'items') as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['product_name'] ?? ''));
            $variant = trim((string) ($item['variant_name'] ?? ''));

            $items[] = [
                'name' => $variant !== '' ? $name.' - '.$variant : $name,
                'qty' => (int) ($item['quantity'] ?? 1),
                'amount' => $this->formatMoney((string) ($item['line_subtotal'] ?? '0')),
                'modifiers' => $this->stringList($item['modifiers'] ?? []),
                'notes' => $this->stringList($item['notes'] ?? []),
            ];
        }

        $rows = [
            ['label' => 'Subtotal', 'value' => $this->formatMoney((string) ($order['subtotal_amount'] ?? '0'))],
        ];

        if (! $this->isZero($order['service_charge_amount'] ?? '0')) {
            $rows[] = ['label' => 'Service Charge', 'value' => $this->formatMoney((string) $order['service_charge_amount'])];
        }

        if (! $this->isZero($order['tax_amount'] ?? '0')) {
            $rows[] = [
                'label' => (bool) ($order['tax_inclusive'] ?? false) ? 'Pajak (incl.)' : 'Pajak',
                'value' => $this->formatMoney((string) $order['tax_amount']),
            ];
        }

        if (! $this->isZero($order['rounding_amount'] ?? '0')) {
            $rows[] = ['label' => 'Pembulatan', 'value' => $this->formatMoney((string) $order['rounding_amount'])];
        }

        $rows[] = [
            'label' => 'TOTAL',
            'value' => $this->formatMoney((string) ($order['grand_total'] ?? '0')),
            'emphasis' => true,
            'divider' => true,
        ];

        $totalPaid = (string) ($order['total_paid'] ?? $order['grand_total'] ?? '0');
        $rows[] = ['label' => 'TOTAL DIBAYAR', 'value' => $this->formatMoney($totalPaid), 'emphasis' => true];

        $payments = [];

        foreach ($this->listValue($order, 'payments') as $payment) {
            if (! is_array($payment)) {
                continue;
            }

            $method = strtoupper(str_replace('_', ' ', (string) ($payment['payment_method'] ?? 'PAYMENT')));
            $details = [];

            if (($payment['payment_method'] ?? null) === 'cash' && isset($payment['cash_received'])) {
                $details[] = 'Tunai '.$this->formatMoney((string) $payment['cash_received'])
                    .' / Kembali '.$this->formatMoney((string) ($payment['change_amount'] ?? '0'));
            }

            if (($payment['reference_number'] ?? null) !== null && $payment['reference_number'] !== '') {
                $details[] = 'Ref: '.$payment['reference_number'];
            }

            if (($payment['external_payment_id'] ?? null) !== null && $payment['external_payment_id'] !== '') {
                $details[] = 'QR Ref: '.$payment['external_payment_id'];
            }

            if (($payment['issuer_label'] ?? null) !== null && $payment['issuer_label'] !== '') {
                $details[] = 'Penerbit: '.$payment['issuer_label'];
            }

            if (($payment['card_last4'] ?? null) !== null && $payment['card_last4'] !== '') {
                $details[] = 'Kartu: **** '.$payment['card_last4'];
            }

            $payments[] = [
                'label' => $method,
                'value' => $this->formatMoney((string) ($payment['amount'] ?? '0')),
                'detail' => $details === [] ? '' : implode(' | ', $details),
            ];
        }

        $notes = [];
        $customerNote = trim((string) ($order['customer_note'] ?? ''));

        if ($customerNote !== '') {
            $notes[] = 'Catatan: '.$customerNote;
        }

        return [
            'type' => 'receipt',
            'chars_per_line' => $width,
            'title' => 'STRUK PEMBAYARAN',
            'subtitle' => $subtitle,
            'header' => $header,
            'meta' => $meta,
            'items' => $items,
            'rows' => $rows,
            'payments' => $payments,
            'notes' => $notes,
            'footer' => ['Terima kasih atas kunjungan Anda!'],
            'is_reprint' => $isReprint,
            'copy_number' => $copy,
            'reprint_reason' => $this->nullableString($context['reprint_reason'] ?? null),
            'open_drawer' => (bool) ($context['cash_payment'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function kot(array $context): array
    {
        $width = $this->width($context);
        $isReprint = (bool) ($context['is_reprint'] ?? false);
        $copy = max(1, (int) ($context['copy_number'] ?? 1));
        $stationName = $this->sanitizeValue($context['station_name'] ?? 'Dapur');
        $round = (int) ($context['round_no'] ?? 0);

        $meta = [
            ['label' => 'Bill', 'value' => (string) ($context['bill_number'] ?? '-')],
            ['label' => 'Meja', 'value' => (string) ($context['table_label'] ?? 'Hold / Takeaway')],
            ['label' => 'Ronde', 'value' => (string) $round],
            ['label' => 'Waktu', 'value' => (string) ($context['datetime'] ?? '-')],
            ['label' => 'Kasir', 'value' => (string) ($context['cashier_username'] ?? '-')],
            ['label' => 'Channel', 'value' => (string) ($context['channel_name'] ?? '-')],
        ];

        $items = [];

        foreach ($this->listValue($context, 'items') as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['product_name'] ?? ''));
            $variant = trim((string) ($item['variant_name'] ?? ''));
            $notes = $item['notes'] ?? null;

            $items[] = [
                'name' => $variant !== '' ? $name.' - '.$variant : $name,
                'qty' => (int) ($item['quantity'] ?? 1),
                'amount' => null,
                'modifiers' => $this->stringList($item['modifiers'] ?? []),
                'notes' => $this->stringList($notes === null || $notes === '' ? [] : [$notes]),
            ];
        }

        $subtitle = [];
        $equal = $context['equal_split'] ?? null;

        if (is_array($equal) && isset($equal['index'], $equal['count'])) {
            $subtitle[] = 'BAGIAN '.(int) $equal['index'].'/'.(int) $equal['count'];
        }

        return [
            'type' => 'kot',
            'chars_per_line' => $width,
            'round_no' => $round,
            'title' => 'TIKET PESANAN',
            'subtitle' => $subtitle,
            'header' => [$stationName],
            'meta' => $meta,
            'items' => $items,
            'rows' => [],
            'payments' => [],
            'notes' => [],
            'footer' => ['--- RONDE '.$round.' ---'],
            'is_reprint' => $isReprint,
            'copy_number' => $copy,
            'reprint_reason' => $this->nullableString($context['reprint_reason'] ?? null),
            'open_drawer' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function void(array $context): array
    {
        $width = $this->width($context);
        $outlet = $this->arrayValue($context, 'outlet');
        $order = $this->arrayValue($context, 'order');

        $items = [];

        foreach ($this->listValue($order, 'items') as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['product_name'] ?? ''));
            $variant = trim((string) ($item['variant_name'] ?? ''));

            $items[] = [
                'name' => $variant !== '' ? $name.' - '.$variant : $name,
                'qty' => (int) ($item['quantity'] ?? 1),
                'amount' => $this->formatMoney((string) ($item['line_subtotal'] ?? '0')),
                'modifiers' => $this->stringList($item['modifiers'] ?? []),
                'notes' => $this->stringList($item['notes'] ?? []),
            ];
        }

        $meta = [
            ['label' => 'No', 'value' => (string) ($order['order_number'] ?? '-')],
            ['label' => 'Waktu Void', 'value' => (string) ($order['voided_at'] ?? '-')],
            ['label' => 'Oleh', 'value' => (string) ($order['voided_by'] ?? '-')],
            ['label' => 'Channel', 'value' => (string) ($order['channel_name'] ?? '-')],
            ['label' => 'Alasan', 'value' => (string) ($order['void_reason'] ?? '-')],
        ];

        $rows = [];

        if (($order['void_total'] ?? null) !== null) {
            $rows[] = [
                'label' => 'TOTAL VOID',
                'value' => $this->formatMoney((string) $order['void_total']),
                'emphasis' => true,
                'divider' => true,
            ];
        }

        return [
            'type' => 'void',
            'chars_per_line' => $width,
            'title' => 'STRUK VOID',
            'subtitle' => ['PEMBATALAN PESANAN'],
            'header' => $this->outletHeader($outlet),
            'meta' => $meta,
            'items' => $items,
            'rows' => $rows,
            'payments' => [],
            'notes' => [],
            'footer' => ['Dokumen ini membatalkan pesanan terkait.'],
            'is_reprint' => (bool) ($context['is_reprint'] ?? false),
            'copy_number' => max(1, (int) ($context['copy_number'] ?? 1)),
            'reprint_reason' => $this->nullableString($context['reprint_reason'] ?? null),
            'open_drawer' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function proforma(array $context): array
    {
        $width = $this->width($context);
        $outlet = $this->arrayValue($context, 'outlet');
        $bill = $this->arrayValue($context, 'bill');

        $subtitle = ['BUKAN BUKTI PEMBAYARAN'];
        $equal = $bill['equal_split'] ?? null;

        if (is_array($equal) && isset($equal['index'], $equal['count'])) {
            $subtitle[] = 'BAGIAN '.(int) $equal['index'].'/'.(int) $equal['count'];
        }

        $meta = [
            ['label' => 'Bill', 'value' => (string) ($bill['bill_number'] ?? '-')],
            ['label' => 'Meja', 'value' => (string) ($bill['table_label'] ?? 'Hold / Takeaway')],
            ['label' => 'Channel', 'value' => (string) ($bill['channel_name'] ?? '-')],
            ['label' => 'Waktu', 'value' => (string) ($bill['opened_at'] ?? '-')],
            ['label' => 'Kasir', 'value' => (string) ($bill['cashier_username'] ?? '-')],
        ];

        if (($bill['guest_label'] ?? null) !== null && $bill['guest_label'] !== '') {
            $meta[] = ['label' => 'Tamu', 'value' => (string) $bill['guest_label']];
        }

        $items = [];

        foreach ($this->listValue($bill, 'items') as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['product_name'] ?? ''));
            $variant = trim((string) ($item['variant_name'] ?? ''));

            $items[] = [
                'name' => $variant !== '' ? $name.' - '.$variant : $name,
                'qty' => (int) ($item['quantity'] ?? 1),
                'amount' => $this->formatMoney((string) ($item['line_subtotal'] ?? '0')),
                'modifiers' => $this->stringList($item['modifiers'] ?? []),
                'notes' => $this->stringList($item['notes'] ?? []),
            ];
        }

        $rows = [
            ['label' => 'Subtotal', 'value' => $this->formatMoney((string) ($bill['subtotal_amount'] ?? '0')), 'emphasis' => true],
        ];

        if (! $this->isZero($bill['grand_total'] ?? '0')) {
            $rows[] = ['label' => 'Total', 'value' => $this->formatMoney((string) $bill['grand_total'])];
        }

        return [
            'type' => 'proforma',
            'chars_per_line' => $width,
            'title' => 'BILL SEMENTARA',
            'subtitle' => $subtitle,
            'header' => $this->outletHeader($outlet),
            'meta' => $meta,
            'items' => $items,
            'rows' => $rows,
            'payments' => [],
            'notes' => ['Pajak & service charge dihitung pada billing final.'],
            'footer' => ['BUKAN BUKTI PEMBAYARAN'],
            'is_reprint' => (bool) ($context['is_reprint'] ?? false),
            'copy_number' => max(1, (int) ($context['copy_number'] ?? 1)),
            'reprint_reason' => $this->nullableString($context['reprint_reason'] ?? null),
            'open_drawer' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function shiftReport(array $context): array
    {
        $width = $this->width($context);
        $outlet = $this->arrayValue($context, 'outlet');
        $shift = $this->arrayValue($context, 'shift');
        $summary = $this->arrayValue($context, 'summary');
        $blind = (bool) ($context['blind_close'] ?? false);

        $meta = [
            ['label' => 'Shift', 'value' => (string) ($shift['id'] ?? '-')],
            ['label' => 'Kasir', 'value' => (string) ($shift['cashier_username'] ?? '-')],
            ['label' => 'Buka', 'value' => (string) ($shift['opened_at'] ?? '-')],
            ['label' => 'Tutup', 'value' => (string) ($shift['closed_at'] ?? '-')],
            ['label' => 'Status', 'value' => (string) ($shift['status'] ?? '-')],
        ];

        $rows = [
            ['label' => 'Saldo Awal', 'value' => $this->formatMoney((string) ($summary['opening_balance'] ?? '0'))],
            ['label' => 'Penjualan Tunai', 'value' => $this->formatMoney((string) ($summary['cash_sales_gross'] ?? '0'))],
            ['label' => 'Void Tunai', 'value' => $this->formatMoney((string) ($summary['in_shift_void_cash_total'] ?? '0'))],
            ['label' => 'Kas Masuk', 'value' => $this->formatMoney((string) ($summary['cash_in_total'] ?? '0'))],
            ['label' => 'Kas Keluar', 'value' => $this->formatMoney((string) ($summary['cash_out_total'] ?? '0'))],
        ];

        if (! $blind) {
            $rows[] = ['label' => 'Kas Seharusnya', 'value' => $this->formatMoney((string) ($summary['expected_balance'] ?? '0'))];

            if (($summary['closing_balance'] ?? null) !== null) {
                $rows[] = ['label' => 'Kas Dihitung', 'value' => $this->formatMoney((string) $summary['closing_balance'])];
            }

            if (($summary['variance'] ?? null) !== null) {
                $rows[] = ['label' => 'Selisih', 'value' => $this->formatMoney((string) $summary['variance'])];
            }
        } elseif (($summary['closing_balance'] ?? null) !== null) {
            $rows[] = ['label' => 'Kas Dihitung', 'value' => $this->formatMoney((string) $summary['closing_balance'])];
        }

        if (! $this->isZero($summary['cash_rounding_total'] ?? '0')) {
            $rows[] = ['label' => 'Pembulatan Tunai', 'value' => $this->formatMoney((string) $summary['cash_rounding_total'])];
        }

        if (! $this->isZero($summary['non_cash_direct_sales_total'] ?? '0')) {
            $rows[] = ['label' => 'Non Tunai Langsung', 'value' => $this->formatMoney((string) $summary['non_cash_direct_sales_total'])];
        }

        if (! $this->isZero($summary['aggregator_sales_total'] ?? '0')) {
            $rows[] = ['label' => 'Aggregator', 'value' => $this->formatMoney((string) $summary['aggregator_sales_total'])];
        }

        $rows[] = ['label' => 'Order Selesai', 'value' => (string) (int) ($summary['order_count_completed'] ?? 0)];
        $rows[] = ['label' => 'Order Void', 'value' => (string) (int) ($summary['order_count_voided_in_shift'] ?? 0)];

        foreach ($this->listValue($summary, 'payment_method_breakdown') as $breakdown) {
            if (! is_array($breakdown)) {
                continue;
            }

            $method = strtoupper(str_replace('_', ' ', (string) ($breakdown['payment_method'] ?? 'OTHER')));
            $rows[] = [
                'label' => 'Bayar '.$method,
                'value' => $this->formatMoney((string) ($breakdown['amount_total'] ?? '0')),
            ];
        }

        return [
            'type' => 'shift_report',
            'chars_per_line' => $width,
            'title' => 'LAPORAN SHIFT',
            'subtitle' => $blind ? ['BLIND CLOSE - TANPA PERBANDINGAN'] : [],
            'header' => $this->outletHeader($outlet),
            'meta' => $meta,
            'items' => [],
            'rows' => $rows,
            'payments' => [],
            'notes' => $blind ? ['Laporan aman untuk kasir (blind close).'] : [],
            'footer' => ['Laporan shift selesai.'],
            'is_reprint' => (bool) ($context['is_reprint'] ?? false),
            'copy_number' => max(1, (int) ($context['copy_number'] ?? 1)),
            'reprint_reason' => $this->nullableString($context['reprint_reason'] ?? null),
            'open_drawer' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function openDrawer(array $context): array
    {
        $width = $this->width($context);

        return [
            'type' => 'open_drawer',
            'chars_per_line' => $width,
            'title' => 'BUKA LACI KAS',
            'subtitle' => [],
            'header' => $this->outletHeader($this->arrayValue($context, 'outlet')),
            'meta' => [
                ['label' => 'Waktu', 'value' => (string) ($context['datetime'] ?? '-')],
                ['label' => 'Oleh', 'value' => (string) ($context['username'] ?? '-')],
                ['label' => 'Alasan', 'value' => (string) ($context['reason'] ?? '-')],
            ],
            'items' => [],
            'rows' => [],
            'payments' => [],
            'notes' => [],
            'footer' => ['Laci kas dibuka.'],
            'is_reprint' => (bool) ($context['is_reprint'] ?? false),
            'copy_number' => max(1, (int) ($context['copy_number'] ?? 1)),
            'reprint_reason' => $this->nullableString($context['reprint_reason'] ?? null),
            'open_drawer' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function testPrint(array $context): array
    {
        $width = $this->width($context);

        return [
            'type' => 'test_print',
            'chars_per_line' => $width,
            'title' => 'TES CETAK PRINTER',
            'subtitle' => [],
            'header' => $this->outletHeader($this->arrayValue($context, 'outlet')),
            'meta' => [
                ['label' => 'Printer', 'value' => (string) ($context['printer_name'] ?? '-')],
                ['label' => 'Kolom', 'value' => (string) $width],
                ['label' => 'Koneksi', 'value' => (string) ($context['connection_label'] ?? '-')],
                ['label' => 'Waktu', 'value' => (string) ($context['datetime'] ?? '-')],
            ],
            'items' => [],
            'rows' => [
                ['label' => 'Halo', 'value' => 'Printer siap digunakan'],
            ],
            'payments' => [],
            'notes' => [],
            'footer' => ['Koneksi printer berhasil.'],
            'is_reprint' => false,
            'copy_number' => 1,
            'reprint_reason' => null,
            'open_drawer' => false,
        ];
    }

    /**
     * Render a structured document into ESC/POS bytes. Every printable text
     * row is strictly wrapped to `chars_per_line` ASCII columns.
     *
     * @param  array<string, mixed>  $document
     */
    public function render(array $document): string
    {
        $width = $this->width($document);
        $isReprint = (bool) ($document['is_reprint'] ?? false);
        $copy = max(1, (int) ($document['copy_number'] ?? 1));
        $reason = $this->nullableString($document['reprint_reason'] ?? null);

        $out = $this->encoder::CMD_INIT."\n";

        if ($isReprint) {
            $out .= $this->centered('*** CETAK ULANG ***', $width, true);
            $out .= $this->centered('Salinan ke-'.$copy, $width);

            if ($reason !== null) {
                $out .= $this->centeredWrapped('Alasan: '.$reason, $width);
            }

            $out .= $this->encoder->divider($width)."\n";
        }

        $out .= $this->centeredWrapped((string) ($document['title'] ?? ''), $width, true);

        foreach ($this->stringList($document['subtitle'] ?? []) as $line) {
            $out .= $this->centeredWrapped($line, $width);
        }

        foreach ($this->stringList($document['header'] ?? []) as $line) {
            $out .= $this->centeredWrapped($line, $width);
        }

        $meta = $this->listValue($document, 'meta');

        if ($meta !== []) {
            $out .= $this->encoder->divider($width)."\n";

            foreach ($meta as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $out .= $this->encoder->row((string) ($entry['label'] ?? ''), (string) ($entry['value'] ?? ''), $width)."\n";
            }
        }

        $items = $this->listValue($document, 'items');

        if ($items !== []) {
            $out .= $this->encoder->divider($width)."\n";

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $out .= $this->renderItem($item, $width);
            }
        }

        $rows = $this->listValue($document, 'rows');

        if ($rows !== []) {
            $out .= $this->encoder->divider($width)."\n";

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                if ((bool) ($row['divider'] ?? false)) {
                    $out .= $this->encoder->divider($width)."\n";
                }

                $line = $this->encoder->row((string) ($row['label'] ?? ''), (string) ($row['value'] ?? ''), $width);

                if ((bool) ($row['emphasis'] ?? false)) {
                    $line = $this->encoder->boldOn().$line.$this->encoder->boldOff();
                }

                $out .= $line."\n";
            }
        }

        $payments = $this->listValue($document, 'payments');

        if ($payments !== []) {
            $out .= $this->encoder->divider($width)."\n";

            foreach ($payments as $payment) {
                if (! is_array($payment)) {
                    continue;
                }

                $out .= $this->encoder->row((string) ($payment['label'] ?? ''), (string) ($payment['value'] ?? ''), $width)."\n";

                $detail = trim((string) ($payment['detail'] ?? ''));

                if ($detail !== '') {
                    $out .= $this->encoder->indent($detail, 2, $width)."\n";
                }
            }
        }

        $notes = $this->stringList($document['notes'] ?? []);

        if ($notes !== []) {
            $out .= $this->encoder->divider($width)."\n";

            foreach ($notes as $note) {
                $out .= $this->encoder->indent($note, 0, $width)."\n";
            }
        }

        foreach ($this->stringList($document['footer'] ?? []) as $line) {
            $out .= $this->centeredWrapped($line, $width);
        }

        if ($isReprint) {
            $out .= $this->encoder->divider($width)."\n";
            $out .= $this->centered('*** CETAK ULANG ***', $width, true);
        }

        $openDrawer = (bool) ($document['open_drawer'] ?? false);

        if ($openDrawer && ! $isReprint && $copy === 1) {
            $out .= $this->encoder->pulse()."\n";
        }

        $out .= $this->encoder->feed(3).$this->encoder->cut();

        return $out;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function renderItem(array $item, int $width): string
    {
        $name = trim((string) ($item['name'] ?? ''));
        $qty = (int) ($item['qty'] ?? 1);
        $text = $qty > 1 ? $qty.'x '.$name : $name;
        $amount = trim((string) ($item['amount'] ?? ''));
        $out = '';

        if ($amount !== '') {
            $available = $width - strlen($amount) - 1;

            if ($available >= 8) {
                $lines = $this->encoder->wrapFirstLine($text, $available, $width);

                if ($lines === []) {
                    $lines = [''];
                }

                $first = array_shift($lines);
                $out .= $this->encoder->row((string) $first, $amount, $width)."\n";

                foreach ($lines as $line) {
                    $out .= $line."\n";
                }
            } else {
                $out .= $this->wrappedLeft($text, $width);
                $out .= $this->encoder->row('', $amount, $width)."\n";
            }
        } else {
            $out .= $this->wrappedLeft($text, $width);
        }

        foreach ($this->stringList($item['modifiers'] ?? []) as $modifier) {
            $out .= $this->encoder->indent('+ '.$modifier, 2, $width)."\n";
        }

        foreach ($this->stringList($item['notes'] ?? []) as $note) {
            $out .= $this->encoder->indent('* '.$note, 2, $width)."\n";
        }

        return $out;
    }

    private function wrappedLeft(string $text, int $width): string
    {
        $out = '';

        foreach ($this->encoder->wrap($text, $width) as $line) {
            $out .= $line."\n";
        }

        return $out;
    }

    private function centeredWrapped(string $text, int $width, bool $bold = false): string
    {
        $out = '';

        foreach ($this->encoder->wrap($text, $width) as $line) {
            $out .= $this->centered($line, $width, $bold);
        }

        return $out;
    }

    private function centered(string $text, int $width, bool $bold = false): string
    {
        $line = $this->encoder->center($text, $width);

        if ($bold) {
            $line = $this->encoder->boldOn().$line.$this->encoder->boldOff();
        }

        return $line."\n";
    }

    /**
     * @param  array<string, mixed>  $outlet
     * @return list<string>
     */
    private function outletHeader(array $outlet): array
    {
        $lines = [];
        $name = trim((string) ($outlet['name'] ?? ''));

        if ($name !== '') {
            $lines[] = strtoupper($name);
        }

        $address = trim((string) ($outlet['address'] ?? ''));

        if ($address !== '') {
            $lines[] = $address;
        }

        $phone = trim((string) ($outlet['phone'] ?? ''));

        if ($phone !== '') {
            $lines[] = 'Telp: '.$phone;
        }

        return $lines;
    }

    private function formatMoney(string $amount): string
    {
        $value = trim($amount);

        if ($value === '') {
            $value = '0';
        }

        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $value, $matches) !== 1) {
            return 'Rp 0';
        }

        $negative = $matches[1] === '-';
        $integer = ltrim($matches[2], '0');
        $integer = $integer === '' ? '0' : $integer;
        $decimal = isset($matches[3]) ? rtrim($matches[3], '0') : '';
        $grouped = strrev(implode('.', str_split(strrev($integer), 3)));

        return ($negative ? '-' : '').'Rp '.$grouped.($decimal !== '' ? ','.$decimal : '');
    }

    private function isZero(mixed $value): bool
    {
        $amount = trim((string) $value);

        if ($amount === '') {
            return true;
        }

        return preg_match('/^-?0+(?:\.0+)?$/', $amount) === 1;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function width(array $context): int
    {
        $width = (int) ($context['chars_per_line'] ?? 32);

        return in_array($width, [32, 42, 48], true) ? $width : 32;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function arrayValue(array $context, string $key): array
    {
        $value = $context[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<mixed>
     */
    private function listValue(array $context, string $key): array
    {
        $value = $context[$key] ?? [];

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = $value === '' ? [] : [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $item) {
            if (is_string($item) || is_int($item) || is_float($item)) {
                $text = trim((string) $item);

                if ($text !== '') {
                    $out[] = $text;
                }
            }
        }

        return $out;
    }

    private function sanitizeValue(mixed $value): string
    {
        return $this->encoder->sanitize((string) $value);
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
