<?php

use App\Services\Printing\EscPosEncoder;
use App\Services\Printing\PrintDocumentBuilder;

function escPosEncoder(): EscPosEncoder
{
    return new EscPosEncoder;
}

it('sanitizes typographic characters and strips control and non-ascii bytes', function () {
    $encoder = escPosEncoder();

    $raw = "Kopi—Susu – Enak ×2 · 12\u{00A0}000 ‘enak’ “oke”\r\n\t\x00\x07\x1B@\x1D\x10\x7F\u{00E9}\u{FFFD}";
    $clean = $encoder->sanitize($raw);

    expect($clean)->toBe("Kopi-Susu - Enak x2 . 12 000 'enak' \"oke\"  @e")
        ->and(preg_match('/[^\x20-\x7E]/', $clean))->toBe(0)
        ->and($clean)->not->toContain("\x1B")
        ->and($clean)->not->toContain("\x1D")
        ->and($clean)->not->toContain("\x00");
});

it('strips raw ESC GS and control injection from document fields', function () {
    $builder = new PrintDocumentBuilder(escPosEncoder());

    $bytes = $builder->render([
        'chars_per_line' => 32,
        'title' => "TES\x1B@\x1D\x00",
        'header' => ["OUT.LET\x07\x1B\x00"],
        'meta' => [['label' => "A\x1Bp\x00", 'value' => "B\x1D\x00"]],
        'items' => [],
        'rows' => [],
        'payments' => [],
        'notes' => [],
        'footer' => [],
        'is_reprint' => false,
        'copy_number' => 1,
        'open_drawer' => false,
    ]);

    expect(substr_count($bytes, EscPosEncoder::CMD_INIT))->toBe(1)
        ->and($bytes)->toStartWith(EscPosEncoder::CMD_INIT)
        ->and(substr_count($bytes, EscPosEncoder::CMD_PULSE))->toBe(0)
        ->and($bytes)->not->toContain("TES\x1B@")
        ->and($bytes)->toContain('TES')
        ->and($bytes)->toContain('OUT.LET')
        ->and($bytes)->toContain('A')
        ->and($bytes)->toContain('B');
});

it('wraps to 32 42 and 48 columns with every printable line within bounds', function () {
    $encoder = escPosEncoder();
    $text = 'Nasi Goreng Spesial dengan Telur Mata Sapi dan Sambal Bawang Super Panjang Sekali';

    foreach ([32, 42, 48] as $width) {
        $lines = $encoder->wrap($text, $width);

        expect($lines)->not->toBeEmpty();

        foreach ($lines as $line) {
            expect(strlen($line))->toBeLessThanOrEqual($width);
        }

        expect(implode(' ', $lines))->toBe($text);
    }
});

it('wraps an unbroken token without exceeding the line width', function () {
    $encoder = escPosEncoder();
    $token = str_repeat('ABCDEFGHIJ', 4);

    $lines = $encoder->wrap($token, 32);

    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toHaveLength(32)
        ->and($lines[1])->toHaveLength(8)
        ->and(implode('', $lines))->toBe($token);
});

it('gives the right column priority in rows', function () {
    $encoder = escPosEncoder();
    $row = $encoder->row('Pembayaran Tunai Sangat Panjang', 'Rp 1.234.567', 32);

    expect(strlen($row))->toBe(32)
        ->and($row)->toEndWith('Rp 1.234.567')
        ->and(trim(substr($row, 0, -strlen('Rp 1.234.567'))))->toBe('Pembayaran Tunai Sa');

    $longRight = $encoder->row('Label', str_repeat('9', 40), 32);
    expect(strlen($longRight))->toBe(32)
        ->and($longRight)->toBe(str_repeat('9', 32));
});

it('renders a deterministic golden byte document', function () {
    $builder = new PrintDocumentBuilder(escPosEncoder());

    $bytes = $builder->render([
        'chars_per_line' => 32,
        'title' => 'TES CETAK',
        'header' => [],
        'meta' => [['label' => 'Printer', 'value' => 'Kasir']],
        'items' => [],
        'rows' => [],
        'payments' => [],
        'notes' => [],
        'footer' => [],
        'is_reprint' => false,
        'copy_number' => 1,
        'open_drawer' => false,
    ]);

    $metaRow = 'Printer'.str_repeat(' ', 32 - strlen('Printer') - strlen('Kasir')).'Kasir';

    $expected = "\x1B@\n"
        ."\x1BE\x01".str_repeat(' ', intdiv(32 - strlen('TES CETAK'), 2)).'TES CETAK'."\x1BE\x00\n"
        .str_repeat('-', 32)."\n"
        .$metaRow."\n"
        ."\x1Bd\x03"
        ."\x1DV\x00";

    expect($bytes)->toBe($expected)
        ->and(hash('sha256', $bytes))->toBe(hash('sha256', $expected));
});

it('applies the cash drawer pulse only to the first copy of a non-reprint cash receipt', function () {
    $builder = new PrintDocumentBuilder(escPosEncoder());

    $context = [
        'chars_per_line' => 32,
        'outlet' => ['name' => 'Outlet Satu'],
        'order' => [
            'order_number' => 'ORD-1',
            'datetime' => '26/12/2026 10:00',
            'cashier' => 'kasir',
            'channel_name' => 'Dine In',
            'items' => [[
                'product_name' => 'Kopi Susu',
                'variant_name' => 'Large',
                'quantity' => 2,
                'line_subtotal' => '50000.00',
                'modifiers' => ['Less Sugar'],
                'notes' => ['Tanpa es'],
            ]],
            'payments' => [[
                'payment_method' => 'cash',
                'amount' => '50000.00',
                'cash_received' => '100000.00',
                'change_amount' => '50000.00',
            ]],
            'subtotal_amount' => '50000.00',
            'service_charge_amount' => '0.00',
            'tax_amount' => '0.00',
            'tax_inclusive' => false,
            'rounding_amount' => '0.00',
            'grand_total' => '50000.00',
            'total_paid' => '50000.00',
            'equal_split' => ['index' => 2, 'count' => 4],
        ],
        'cash_payment' => true,
    ];

    $receipt = $builder->receipt($context);
    $bytes = $builder->render($receipt);

    expect($bytes)->toContain(EscPosEncoder::CMD_PULSE)
        ->and($bytes)->toContain('BAGIAN 2/4')
        ->and($bytes)->toContain('Rp 50.000')
        ->and($bytes)->toMatch('/\x1B@/')
        ->and($bytes)->toEndWith(EscPosEncoder::CMD_CUT);

    $reprint = $builder->receipt($context);
    $reprint['is_reprint'] = true;
    $reprint['copy_number'] = 2;
    $reprint['reprint_reason'] = 'Pelanggan minta salinan';
    $reprintBytes = $builder->render($reprint);

    expect($reprintBytes)->not->toContain(EscPosEncoder::CMD_PULSE)
        ->and(substr_count($reprintBytes, '*** CETAK ULANG ***'))->toBe(2)
        ->and($reprintBytes)->toContain('Salinan ke-2')
        ->and($reprintBytes)->toContain('Pelanggan minta salinan');

    $nonCash = $builder->receipt([...$context, 'cash_payment' => false]);
    expect($builder->render($nonCash))->not->toContain(EscPosEncoder::CMD_PULSE);
});

it('renders a kot without prices and only the requested round', function () {
    $builder = new PrintDocumentBuilder(escPosEncoder());

    $document = $builder->kot([
        'chars_per_line' => 42,
        'station_name' => 'Dapur',
        'bill_number' => 'BILL-1',
        'table_label' => 'A01',
        'round_no' => 2,
        'datetime' => '26/12/2026 10:05',
        'cashier_username' => 'kasir',
        'channel_name' => 'Dine In',
        'equal_split' => ['index' => 1, 'count' => 2],
        'items' => [[
            'product_name' => 'Nasi Goreng',
            'variant_name' => 'Spicy',
            'quantity' => 1,
            'modifiers' => ['Extra Egg'],
            'notes' => 'Tanpa acar',
        ]],
    ]);

    $bytes = $builder->render($document);

    expect($bytes)->toContain('TIKET PESANAN')
        ->and($bytes)->toContain('BAGIAN 1/2')
        ->and($bytes)->toContain('Ronde')
        ->and($bytes)->toContain('Nasi Goreng - Spicy')
        ->and($bytes)->toContain('+ Extra Egg')
        ->and($bytes)->toContain('* Tanpa acar')
        ->and($bytes)->not->toContain('Rp')
        ->and($bytes)->not->toContain('Harga')
        ->and($bytes)->not->toContain(EscPosEncoder::CMD_PULSE);

    foreach (explode("\n", $bytes) as $line) {
        // Control sequences are embedded; printable runs stay within 42 cols.
        $printable = preg_replace('/\x1B[@Eda][\x00-\x06]?|\x1DV\x00/', '', $line) ?? '';
        expect(strlen($printable))->toBeLessThanOrEqual(42);
    }
});

it('hides expected cash and variance in a blind close shift report', function () {
    $builder = new PrintDocumentBuilder(escPosEncoder());

    $base = [
        'chars_per_line' => 32,
        'outlet' => ['name' => 'Outlet Satu'],
        'shift' => [
            'id' => 10,
            'cashier_username' => 'kasir',
            'opened_at' => '26/12/2026 08:00',
            'closed_at' => '26/12/2026 16:00',
            'status' => 'closed',
        ],
        'summary' => [
            'opening_balance' => '500000.00',
            'cash_sales_gross' => '100000.00',
            'in_shift_void_cash_total' => '0.00',
            'cash_in_total' => '0.00',
            'cash_out_total' => '0.00',
            'expected_balance' => '600000.00',
            'closing_balance' => '590000.00',
            'variance' => '-10000.00',
            'order_count_completed' => 2,
            'order_count_voided_in_shift' => 0,
            'cash_rounding_total' => '0.00',
            'non_cash_direct_sales_total' => '0.00',
            'aggregator_sales_total' => '0.00',
            'payment_method_breakdown' => [
                ['payment_method' => 'cash', 'amount_total' => '100000.00'],
            ],
        ],
    ];

    $blindBytes = $builder->render($builder->shiftReport([...$base, 'blind_close' => true]));
    $fullBytes = $builder->render($builder->shiftReport([...$base, 'blind_close' => false]));

    expect($blindBytes)->toContain('BLIND CLOSE')
        ->and($blindBytes)->toContain('Saldo Awal')
        ->and($blindBytes)->toContain('Penjualan Tunai')
        ->and($blindBytes)->not->toContain('Kas Seharusnya')
        ->and($blindBytes)->not->toContain('Selisih')
        ->and($fullBytes)->toContain('Kas Seharusnya')
        ->and($fullBytes)->toContain('Rp 600.000')
        ->and($fullBytes)->toContain('Rp 590.000')
        ->and($fullBytes)->toContain('-Rp 10.000');
});

it('pulses the drawer on an open drawer job but not on its reprint', function () {
    $builder = new PrintDocumentBuilder(escPosEncoder());

    $doc = $builder->openDrawer([
        'chars_per_line' => 32,
        'outlet' => ['name' => 'Outlet Satu'],
        'datetime' => '26/12/2026 11:00',
        'username' => 'kasir',
        'reason' => 'Kembalian pelanggan',
    ]);

    expect($builder->render($doc))->toContain(EscPosEncoder::CMD_PULSE);

    $doc['is_reprint'] = true;
    $doc['copy_number'] = 2;
    expect($builder->render($doc))->not->toContain(EscPosEncoder::CMD_PULSE);
});
