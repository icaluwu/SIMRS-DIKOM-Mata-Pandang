<?php

namespace App\Services\Parsers;

use App\Contracts\EyeReportParserInterface;
use App\Data\EyeExamPayload;
use App\Enums\EyeModality;
use App\Services\Parsers\Concerns\ParsesReportText;

/**
 * Zeiss Humphrey Field Analyzer 3 - Central 24-2 Threshold (Single Field Analysis).
 *
 * Catatan: regex mengikuti template laporan umum (tanpa DICOM/FORUM). Validasi dengan PDF nyata RS.
 */
class ZeissHfaParser implements EyeReportParserInterface
{
    use ParsesReportText;

    public function modality(): EyeModality
    {
        return EyeModality::VISUAL_FIELD;
    }

    public function parse(string $text): EyeExamPayload
    {
        $text = $this->normalise($text);

        $eye = $this->detectEye($text);
        $flags = [];

        $flText = $this->fixationText($text);
        $flPct = $this->fixationPct($text, $flText);
        $fpPct = $this->matchFloat($text, '/False\s*POS(?:\s*Errors?)?\s*[:=]?\s*(\d+(?:[.,]\d+)?)\s*%/i')
            ?? $this->matchFloat($text, '/False\s+Positive(?:\s+Errors?)?\s*[:=]?\s*(\d+(?:[.,]\d+)?)\s*%/i');
        $fnPct = $this->matchFloat($text, '/False\s*NEG(?:\s*Errors?)?\s*[:=]?\s*(\d+(?:[.,]\d+)?)\s*%/i')
            ?? $this->matchFloat($text, '/False\s+Negative(?:\s+Errors?)?\s*[:=]?\s*(\d+(?:[.,]\d+)?)\s*%/i');

        if ($flPct === null && $fpPct === null && $fnPct === null) {
            $flags[] = 'reliability_data_missing';
        }
        if ($flPct !== null && $flPct > (float) config('eye.hfa.fixation_losses_max_pct', 20)) {
            $flags[] = 'fixation_losses_gt_20';
        }
        if ($fpPct !== null && $fpPct > (float) config('eye.hfa.false_pos_max_pct', 15)) {
            $flags[] = 'false_pos_gt_15';
        }
        if ($fnPct !== null && $fnPct > (float) config('eye.hfa.false_neg_max_pct', 33)) {
            $flags[] = 'false_neg_gt_33';
        }

        $ghtLabel = $this->matchString($text, '/\bGHT\s*[:=]?\s*([^\n]+)/i');
        $classification = $this->classification($ghtLabel);

        $metrics = [
            'strategy' => $this->matchString($text, '/Strategy\s*[:=]?\s*(SITA\s+(?:Standard|Fast|Faster)|Full\s+Threshold|FastPac)/i'),
            'stimulus' => $this->matchString($text, '/Stimulus\s*[:=]?\s*([IVX]+\s*[,\/]?\s*(?:White|Red|Blue|Yellow)?)/i'),
            'duration_seconds' => $this->durationSeconds($text),
            'rx' => $this->matchString($text, '/\bRx\s*[:=]?\s*([^\n]+)/i'),
            'reliability' => [
                'fixation_losses' => $flText,
                'fixation_losses_pct' => $flPct,
                'false_pos_pct' => $fpPct,
                'false_neg_pct' => $fnPct,
                'flags' => $flags,
            ],
            'indices' => [
                'ght_label' => $ghtLabel,
                'vfi_pct' => $this->matchFloat($text, '/\bVFI\s*[:=]?\s*(\d+(?:[.,]\d+)?)\s*%/i'),
                'md_db' => $this->matchFloat($text, '/\bMD\s*[:=]?\s*([+\-−]?\d+(?:[.,]\d+)?)\s*dB/i'),
                'md_p_value' => $this->pValue($text, 'MD'),
                'psd_db' => $this->matchFloat($text, '/\bPSD\s*[:=]?\s*([+\-−]?\d+(?:[.,]\d+)?)\s*dB/i'),
                'psd_p_value' => $this->pValue($text, 'PSD'),
            ],
            'warnings' => $flags,
        ];

        $notes = $this->matchString($text, '/Comments?\s*[:=]?\s*([^\n]+)/i');

        return new EyeExamPayload(
            modality: $this->modality(),
            classificationOd: $eye === 'OD' || $eye === 'OU' ? $classification : null,
            classificationOs: $eye === 'OS' || $eye === 'OU' ? $classification : null,
            isLowReliability: $flags !== [],
            metricsOd: $eye === 'OD' || $eye === 'OU' ? $metrics : null,
            metricsOs: $eye === 'OS' || $eye === 'OU' ? $metrics : null,
            asymmetryData: null,
            laterality: $eye,
            technicianNotes: $notes,
            warnings: $flags,
        );
    }

    /** @return list<array{path: string, label: string, unit: ?string, type: 'int'|'float'|'string'|'bool', group: string}> */
    public function fields(): array
    {
        return [
            ['path' => 'strategy', 'label' => 'Strategy', 'unit' => null, 'type' => 'string', 'group' => 'Parameter Uji'],
            ['path' => 'stimulus', 'label' => 'Stimulus', 'unit' => null, 'type' => 'string', 'group' => 'Parameter Uji'],
            ['path' => 'duration_seconds', 'label' => 'Duration', 'unit' => 'detik', 'type' => 'int', 'group' => 'Parameter Uji'],
            ['path' => 'rx', 'label' => 'Rx', 'unit' => null, 'type' => 'string', 'group' => 'Parameter Uji'],
            ['path' => 'reliability.fixation_losses', 'label' => 'Fixation Losses', 'unit' => null, 'type' => 'string', 'group' => 'Reliabilitas'],
            ['path' => 'reliability.fixation_losses_pct', 'label' => 'Fixation Losses', 'unit' => '%', 'type' => 'float', 'group' => 'Reliabilitas'],
            ['path' => 'reliability.false_pos_pct', 'label' => 'False POS Errors', 'unit' => '%', 'type' => 'float', 'group' => 'Reliabilitas'],
            ['path' => 'reliability.false_neg_pct', 'label' => 'False NEG Errors', 'unit' => '%', 'type' => 'float', 'group' => 'Reliabilitas'],
            ['path' => 'indices.ght_label', 'label' => 'GHT', 'unit' => null, 'type' => 'string', 'group' => 'Indeks Global'],
            ['path' => 'indices.vfi_pct', 'label' => 'VFI', 'unit' => '%', 'type' => 'float', 'group' => 'Indeks Global'],
            ['path' => 'indices.md_db', 'label' => 'MD', 'unit' => 'dB', 'type' => 'float', 'group' => 'Indeks Global'],
            ['path' => 'indices.md_p_value', 'label' => 'MD P-value', 'unit' => null, 'type' => 'string', 'group' => 'Indeks Global'],
            ['path' => 'indices.psd_db', 'label' => 'PSD', 'unit' => 'dB', 'type' => 'float', 'group' => 'Indeks Global'],
            ['path' => 'indices.psd_p_value', 'label' => 'PSD P-value', 'unit' => null, 'type' => 'string', 'group' => 'Indeks Global'],
        ];
    }

    private function detectEye(string $text): string
    {
        if (preg_match('/\b(OU)\b|both\s+eyes?/i', $text) === 1) {
            return 'OU';
        }

        $od = preg_match('/\bOD\b|right\s+eye/i', $text) === 1;
        $os = preg_match('/\bOS\b|left\s+eye/i', $text) === 1;

        return match (true) {
            $od && ! $os => 'OD',
            $os && ! $od => 'OS',
            default => 'OD',
        };
    }

    private function fixationText(string $text): ?string
    {
        $raw = $this->matchString($text, '/Fixation\s+Losses\s*[:=]?\s*([^\n]+)/i');
        if ($raw === null) {
            return null;
        }
        if (preg_match('/^(\d+)\s*\/\s*(\d+)/', $raw, $m) === 1) {
            return $m[1].'/'.$m[2];
        }
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*%/', $raw, $m) === 1) {
            return str_replace(',', '.', $m[1]).'%';
        }

        return null;
    }

    private function fixationPct(string $text, ?string $flText): ?float
    {
        if (preg_match('/Fixation\s+Losses\s*[:=]?\s*\d+\s*\/\s*\d+\s*\(?\s*(\d+(?:[.,]\d+)?)\s*%\s*\)?/i', $text, $m) === 1) {
            return $this->num($m[1]);
        }
        if ($flText !== null && preg_match('/^(\d+)\s*\/\s*(\d+)$/', $flText, $m) === 1) {
            $den = (int) $m[2];

            return $den > 0 ? round((int) $m[1] / $den * 100, 1) : null;
        }
        if ($flText !== null && str_ends_with($flText, '%')) {
            return $this->num(substr($flText, 0, -1));
        }

        return null;
    }

    private function durationSeconds(string $text): ?int
    {
        if (preg_match('/Duration\s*[:=]?\s*(\d{1,3}):(\d{2})/i', $text, $m) === 1) {
            return ((int) $m[1]) * 60 + (int) $m[2];
        }

        return null;
    }

    private function pValue(string $text, string $index): ?string
    {
        $pattern = '/\b'.$index.'\s*[:=]?\s*[+\-−]?\d+(?:[.,]\d+)?\s*dB\s*\(?\s*(P\s*[<≤]\s*\d+\s*%)\)?/i';

        return $this->matchString($text, $pattern);
    }
}
