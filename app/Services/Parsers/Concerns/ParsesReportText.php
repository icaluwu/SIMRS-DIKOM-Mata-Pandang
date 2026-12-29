<?php

namespace App\Services\Parsers\Concerns;

trait ParsesReportText
{
    protected function normalise(string $text): string
    {
        $text = str_replace(["\u{00A0}", "\r\n", "\r"], [' ', "\n", "\n"], $text);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n{2,}/', "\n", $text) ?? $text;

        return trim($text);
    }

    protected function num(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $value = trim(str_replace(['−', '–', ','], ['-', '-', '.'], $value));

        return is_numeric($value) ? (float) $value : null;
    }

    /** Ambil angka pertama dari regex yang group 1-nya nilai. */
    protected function matchFloat(string $text, string $pattern): ?float
    {
        return preg_match($pattern, $text, $m) === 1 ? $this->num($m[1] ?? null) : null;
    }

    protected function matchString(string $text, string $pattern): ?string
    {
        if (preg_match($pattern, $text, $m) !== 1) {
            return null;
        }
        $value = trim($m[1] ?? '');

        return $value === '' ? null : $value;
    }

    /**
     * Semua pasangan angka pada satu baris (kolom OD lalu OS) sesuai urutan kemunculan.
     *
     * @return list<array{0: ?float, 1: ?float}>
     */
    protected function allPairs(string $text, string $pattern): array
    {
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        return array_map(
            fn (array $m): array => [$this->num($m[1] ?? null), $this->num($m[2] ?? null)],
            $matches,
        );
    }

    protected function pair(array $pairs, int $index = 0): array
    {
        return $pairs[$index] ?? [null, null];
    }

    /** Petakan teks klasifikasi alat ke nilai internal. */
    protected function classification(?string $label): ?string
    {
        $l = strtolower(trim((string) $label));
        if ($l === '') {
            return null;
        }
        if (str_contains($l, 'within normal') || str_contains($l, 'wnl')) {
            return 'normal';
        }
        if (str_contains($l, 'borderline')) {
            return 'borderline';
        }
        if (str_contains($l, 'outside') || str_contains($l, 'general reduction')) {
            return 'outside';
        }

        return null;
    }
}
