<?php

namespace App\Services\Parsers;

use App\Contracts\EyeReportParserInterface;
use App\Data\EyeExamPayload;
use App\Enums\EyeModality;
use App\Services\Parsers\Concerns\ParsesReportText;

/**
 * Heidelberg Engineering OCT - RNFL Single Exam Report OU (via HEYEX export).
 *
 * Catatan: regex mengikuti template laporan umum. Wajib validasi dengan PDF nyata RS;
 * setiap variasi tata letak cukup ditambah pola alternatif di metode ekstraksi.
 */
class HeidelbergOctParser implements EyeReportParserInterface
{
    use ParsesReportText;

    private const QUADRANT_KEYS = ['S', 'I', 'N', 'T'];

    private const REGION_KEYS = ['TS', 'NS', 'NI', 'TI', 'N', 'T'];

    public function modality(): EyeModality
    {
        return EyeModality::OCT_RNFL;
    }

    public function parse(string $text): EyeExamPayload
    {
        $text = $this->normalise($text);

        $odBlock = $this->extractEyeBlock($text, 'OD');
        $osBlock = $this->extractEyeBlock($text, 'OS');
        $hasSplit = $odBlock !== null && $osBlock !== null;

        // Laporan tanpa pemisah OD/OS (satu kolom gabungan): pakai blok yang sama untuk keduanya.
        $od = $this->parseEye($odBlock ?? $text, $text);
        $os = $this->parseEye($osBlock ?? $text, $text);

        $warnings = array_values(array_unique([...$od['warnings'], ...$os['warnings']]));
        $lowReliability = $warnings !== [];

        return new EyeExamPayload(
            modality: $this->modality(),
            classificationOd: $od['classification'],
            classificationOs: $os['classification'],
            isLowReliability: $lowReliability,
            metricsOd: $od['metrics'],
            metricsOs: $os['metrics'],
            asymmetryData: $this->asymmetry($od['metrics'], $os['metrics']),
            laterality: $hasSplit ? 'OU' : 'OU',
            technicianNotes: null,
            warnings: $warnings,
        );
    }

    /** @return list<array{path: string, label: string, unit: ?string, type: 'int'|'float'|'string'|'bool', group: string}> */
    public function fields(): array
    {
        $quadrants = [
            'S' => 'Superior',
            'I' => 'Inferior (I)',
            'N' => 'Nasal (N)',
            'T' => 'Temporal (T)',
        ];
        $regions = [
            'TS' => 'Temp-Sup',
            'NS' => 'Nas-Sup',
            'NI' => 'Nas-Inf',
            'TI' => 'Temp-Inf',
            'N' => 'Nasal',
            'T' => 'Temporal',
        ];

        $fields = [
            ['path' => 'quality_score', 'label' => 'Quality Score (Q)', 'unit' => null, 'type' => 'int', 'group' => 'Kualitas'],
            ['path' => 'global_rnfl_um', 'label' => 'Global RNFL (G)', 'unit' => 'µm', 'type' => 'float', 'group' => 'Kualitas'],
            ['path' => 'segmentation_unconfirmed', 'label' => 'Segmentation unconfirmed', 'unit' => null, 'type' => 'bool', 'group' => 'Kualitas'],
        ];
        foreach ($quadrants as $key => $label) {
            $fields[] = ['path' => "quadrants_um.$key", 'label' => "Kuadran $label", 'unit' => 'µm', 'type' => 'float', 'group' => 'Kuadran'];
        }
        foreach ($regions as $key => $label) {
            $fields[] = ['path' => "six_regions_um.$key", 'label' => "Region $label", 'unit' => 'µm', 'type' => 'float', 'group' => '6 Region'];
        }

        return $fields;
    }

    /** @return array{metrics: array<string, mixed>, classification: ?string, warnings: list<string>} */
    private function parseEye(string $block, string $fullText): array
    {
        $warnings = [];

        $quality = $this->extractQuality($block) ?? $this->extractQuality($fullText);
        if ($quality === null) {
            $warnings[] = 'quality_not_found';
        } elseif ($quality < (int) config('eye.oct.min_quality_score', 15)) {
            $warnings[] = 'quality_below_min';
        }

        $global = $this->matchFloat($block, '/Global\s+RNFL\s*\(G\)[^0-9]{0,20}(\d+(?:[.,]\d+)?)/i')
            ?? $this->matchFloat($fullText, '/Global\s+RNFL\s*\(G\)[^0-9]{0,20}(\d+(?:[.,]\d+)?)/i');

        $quadrants = $this->extractLabelled($block, self::QUADRANT_KEYS)
            ?? $this->extractLabelled($fullText, self::QUADRANT_KEYS);
        $sixRegions = $this->extractLabelled($block, self::REGION_KEYS)
            ?? $this->extractLabelled($fullText, self::REGION_KEYS);

        $segmentation = preg_match('/Segmentation\s+(?:is\s+)?(?:not\s+confirmed|unconfirmed)/i', $block) === 1
            || preg_match('/Segmentation\s+(?:is\s+)?(?:not\s+confirmed|unconfirmed)/i', $fullText) === 1;
        if ($segmentation) {
            $warnings[] = 'segmentation_unconfirmed';
        }

        $classification = $this->extractClassification($block) ?? $this->extractClassification($fullText);

        return [
            'metrics' => [
                'quality_score' => $quality === null ? null : (int) round($quality),
                'global_rnfl_um' => $global,
                'quadrants_um' => $quadrants,
                'six_regions_um' => $sixRegions,
                'segmentation_unconfirmed' => $segmentation,
                'warnings' => array_values(array_unique($warnings)),
            ],
            'classification' => $classification,
            'warnings' => $warnings,
        ];
    }

    private function extractQuality(string $block): ?float
    {
        return $this->matchFloat($block, '/Quality\s+Score\s*\(Q\)[^0-9]{0,20}(\d{1,2}(?:\.\d+)?)/i')
            ?? $this->matchFloat($block, '/\bQ\s*[:=]\s*(\d{1,2}(?:\.\d+)?)/i');
    }

    private function extractClassification(string $block): ?string
    {
        $label = $this->matchString($block, '/Classification[^\n]{0,40}?[:=]?\s*(Within\s+Normal\s+Limits|Borderline|Outside\s+Normal\s+Limits|Outside|General\s+Reduction)/i');

        return $this->classification($label);
    }

    /**
     * Ambil blok milik satu mata. Blok dimulai dari header "OD"/"OS" sampai header mata lain atau akhir teks.
     * Kembalikan null bila penanda mata tidak ada (laporan satu kolom gabungan).
     */
    private function extractEyeBlock(string $text, string $eye): ?string
    {
        $other = $eye === 'OD' ? 'OS' : 'OD';

        if (preg_match('/(?:^|\n)[^\n]{0,12}\b'.$eye.'\b\s*[:\-]?\s*(?=\n)/', $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            // Fallback: cari kemunculan header "OD:" / "OS:" di awal baris atau setelah spasi ganda.
            if (preg_match('/(?:^|\n|\s{2,})\b'.$eye.'\b\s*:/', $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
                return null;
            }
        }

        $start = $m[0][1];
        $rest = substr($text, $start + strlen($m[0][0]));

        if (preg_match('/(?:^|\n)[^\n]{0,12}\b'.$other.'\b\s*[:\-]?\s*(?=\n)/', $rest, $next, PREG_OFFSET_CAPTURE) === 1) {
            $rest = substr($rest, 0, $next[0][1]);
        }

        $rest = trim($rest);

        return $rest === '' ? null : $rest;
    }

    /**
     * Ambil angka berurutan setelah label, mis. "S 118  I 112  N 74  T 62".
     *
     * @param  list<string>  $keys
     * @return array<string, ?float>
     */
    private function extractLabelled(string $block, array $keys): ?array
    {
        $patterns = [];
        foreach ($keys as $key) {
            $patterns[] = preg_quote($key, '/').'\s*[:=]?\s*(\d+(?:[.,]\d+)?)';
        }
        $pattern = '/(?<![A-Za-z])'.implode('\s+', $patterns).'/i';

        if (preg_match($pattern, $block, $m) !== 1) {
            return null;
        }

        $out = [];
        foreach ($keys as $i => $key) {
            $out[$key] = $this->num($m[$i + 1] ?? null);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $od
     * @param  array<string, mixed>  $os
     * @return array<string, mixed>
     */
    private function asymmetry(array $od, array $os): array
    {
        $diff = fn (?float $a, ?float $b): ?float => $a === null || $b === null ? null : round($a - $b, 1);

        $quadrantDiff = [];
        foreach (self::QUADRANT_KEYS as $key) {
            $quadrantDiff[$key] = $diff($od['quadrants_um'][$key] ?? null, $os['quadrants_um'][$key] ?? null);
        }
        $regionDiff = [];
        foreach (self::REGION_KEYS as $key) {
            $regionDiff[$key] = $diff($od['six_regions_um'][$key] ?? null, $os['six_regions_um'][$key] ?? null);
        }

        $globalDiff = $diff($od['global_rnfl_um'] ?? null, $os['global_rnfl_um'] ?? null);

        return [
            'global_rnfl_diff_um' => $globalDiff,
            'quadrant_diff_um' => $quadrantDiff,
            'six_region_diff_um' => $regionDiff,
            'computed' => $globalDiff !== null,
        ];
    }
}
