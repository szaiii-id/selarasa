<?php

declare(strict_types=1);

namespace App\Services\Printing;

use Illuminate\Support\Str;

/**
 * Pure ESC/POS byte encoder and safe ASCII text formatter for 58/80mm thermal
 * printers (32/42/48 columns). Never lets raw user text inject control bytes.
 */
final class EscPosEncoder
{
    public const ESC = "\x1B";

    public const GS = "\x1D";

    public const CMD_INIT = self::ESC.'@';

    public const CMD_CUT = self::GS.'V'."\x00";

    /** ESC p 0 25 250: open cash drawer on pin 2. */
    public const CMD_PULSE = self::ESC.'p'."\x00\x19\xFA";

    /**
     * Strictly transliterate common typographic characters, then ASCII-fy the
     * rest and strip every control/non-ASCII byte (including ESC/GS/DLE).
     */
    public function sanitize(string $value): string
    {
        $map = [
            "\u{2014}" => '-', "\u{2013}" => '-', "\u{2212}" => '-', "\u{2015}" => '-',
            "\u{00D7}" => 'x', "\u{2715}" => 'x', "\u{2716}" => 'x',
            "\u{00B7}" => '.', "\u{2022}" => '*', "\u{2023}" => '*',
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{201B}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{201F}" => '"',
            "\u{00AB}" => '"', "\u{00BB}" => '"',
            "\u{2026}" => '...',
            "\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2007}" => ' ', "\u{2009}" => ' ', "\u{2002}" => ' ', "\u{2003}" => ' ',
            "\u{2122}" => 'TM', "\u{00AE}" => '(R)', "\u{00A9}" => '(C)',
            "\u{00B0}" => ' deg',
            "\u{20AC}" => 'EUR', "\u{00A3}" => 'GBP',
        ];

        $value = strtr($value, $map);
        $value = str_replace(["\r\n", "\r", "\n", "\t", "\v", "\f"], ' ', $value);
        $value = Str::ascii($value);
        $value = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';

        return trim($value);
    }

    /**
     * Wrap sanitized text to a maximum column width.
     *
     * @return list<string>
     */
    public function wrap(string $value, int $width): array
    {
        return $this->wrapText($this->sanitize($value), max(1, $width), max(1, $width));
    }

    /**
     * Wrap text with a narrower first line (used for an amount right column).
     *
     * @return list<string>
     */
    public function wrapFirstLine(string $value, int $firstWidth, int $nextWidth): array
    {
        return $this->wrapText(
            $this->sanitize($value),
            max(1, $firstWidth),
            max(1, $nextWidth),
        );
    }

    /**
     * Right-column priority row: the right value is kept intact whenever it
     * fits, and the left label is shortened instead.
     */
    public function row(string $left, string $right, int $width): string
    {
        $width = max(1, $width);
        $left = $this->sanitize($left);
        $right = $this->sanitize($right);

        if ($right === '') {
            return substr($left, 0, $width);
        }

        if (strlen($right) >= $width) {
            return substr($right, 0, $width);
        }

        $maxLeft = $width - strlen($right) - 1;

        if ($maxLeft <= 0) {
            return str_pad($right, $width, ' ', STR_PAD_LEFT);
        }

        if (strlen($left) > $maxLeft) {
            $left = rtrim(substr($left, 0, $maxLeft));
        }

        $padding = max(1, $width - strlen($left) - strlen($right));

        return $left.str_repeat(' ', $padding).$right;
    }

    public function center(string $value, int $width): string
    {
        $text = $this->sanitize($value);
        $width = max(1, $width);

        if (strlen($text) >= $width) {
            return substr($text, 0, $width);
        }

        $left = intdiv($width - strlen($text), 2);

        return str_repeat(' ', $left).$text;
    }

    public function divider(int $width, string $char = '-'): string
    {
        $char = $this->sanitize($char);

        if ($char === '') {
            $char = '-';
        }

        return str_repeat(substr($char, 0, 1), max(1, $width));
    }

    public function indent(string $value, int $columns, int $width): string
    {
        $prefix = str_repeat(' ', max(0, $columns));
        $inner = max(1, $width - strlen($prefix));
        $lines = $this->wrap($value, $inner);

        return implode("\n", array_map(
            static fn (string $line): string => $prefix.$line,
            $lines,
        ));
    }

    public function bold(string $value, bool $enabled = true): string
    {
        return self::ESC.'E'.($enabled ? "\x01" : "\x00").$this->sanitize($value);
    }

    public function boldOn(): string
    {
        return self::ESC.'E'."\x01";
    }

    public function boldOff(): string
    {
        return self::ESC.'E'."\x00";
    }

    public function align(string $alignment): string
    {
        $mode = match ($alignment) {
            'center' => 1,
            'right' => 2,
            default => 0,
        };

        return self::ESC.'a'.chr($mode);
    }

    public function feed(int $lines = 1): string
    {
        return self::ESC.'d'.chr(max(1, min(255, $lines)));
    }

    public function cut(): string
    {
        return self::CMD_CUT;
    }

    public function pulse(): string
    {
        return self::CMD_PULSE;
    }

    /**
     * @return list<string>
     */
    private function wrapText(string $text, int $firstWidth, int $nextWidth): array
    {
        if ($text === '') {
            return [''];
        }

        $parts = preg_split('/\s+/', $text) ?: [];
        $words = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

        if ($words === []) {
            return [''];
        }

        $lines = [];
        $current = '';
        $limit = $firstWidth;

        foreach ($words as $word) {
            $remaining = $word;

            while ($remaining !== '') {
                $space = $current === '' ? 0 : 1;
                $room = $limit - strlen($current) - $space;

                if (strlen($remaining) <= $room) {
                    $current .= ($space === 1 ? ' ' : '').$remaining;
                    $remaining = '';

                    continue;
                }

                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                    $limit = $nextWidth;

                    continue;
                }

                $lines[] = substr($remaining, 0, $limit);
                $remaining = substr($remaining, $limit);
                $limit = $nextWidth;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }
}
