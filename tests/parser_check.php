<?php

/**
 * Self-check parser tanpa framework: php tests/parser_check.php
 * Memakai sampel teks sintetis (bukan PDF RS asli).
 */

spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__.'/../app/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($path)) {
        require $path;
    }
});

if (! function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

use App\Enums\EyeModality;
use App\Services\EyeParserRegistry;

function check(string $name, bool $condition): void
{
    if (! $condition) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
    echo "ok: {$name}\n";
}

$octText = <<<'TXT'
Nerve Fiber Layer - OU
OD:
Quality Score (Q): 31
Global RNFL (G): 96 µm
S 118  I 112  N 74  T 62
TS 130  NS 101  NI 89  TI 90  N 74  T 62
Classification: Within Normal Limits
OS:
Quality Score (Q): 12
Global RNFL (G): 71 µm
S 90  I 84  N 58  T 55
TS 100  NS 70  NI 60  TI 72  N 58  T 55
Classification: Outside Normal Limits
Segmentation unconfirmed
TXT;

$hfaText = <<<'TXT'
Single Field Analysis
Left Eye (OS)
Central 24-2 Threshold Test
Stimulus: III, White
Strategy: SITA Standard
Rx: +1.50 DS -0.50 DC x 180
Duration: 05:32
Fixation Losses: 2/15 (13%)
False POS Errors: 4%
False NEG Errors: 41%
Test Duration: 05:32
GHT: Outside Normal Limits
VFI: 88%
MD: -6.10 dB P<1%
PSD: 4.20 dB P<2%
Comments: Pasien kooperatif
TXT;

$oct = (new EyeParserRegistry)->for('heidelberg_oct')->parse($octText);
check('oct modality', $oct->modality === EyeModality::OCT_RNFL);
check('oct OD Q', $oct->metricsOd['quality_score'] === 31);
check('oct OS G', $oct->metricsOs['global_rnfl_um'] === 71.0);
check('oct quadrant OD S', $oct->metricsOd['quadrants_um']['S'] === 118.0);
check('oct six region OS TI', $oct->metricsOs['six_regions_um']['TI'] === 72.0);
check('oct OD classification', $oct->classificationOd === 'normal');
check('oct OS classification', $oct->classificationOs === 'outside');
check('oct low reliability', $oct->isLowReliability === true);
check('oct warnings', in_array('quality_below_min', $oct->warnings, true) && in_array('segmentation_unconfirmed', $oct->warnings, true));
check('oct asymmetry G', $oct->asymmetryData['global_rnfl_diff_um'] === 25.0);

$hfa = (new EyeParserRegistry)->for('zeiss_hfa')->parse($hfaText);
check('hfa modality', $hfa->modality === EyeModality::VISUAL_FIELD);
check('hfa laterality', $hfa->laterality === 'OS');
check('hfa OD null', $hfa->metricsOd === null && $hfa->metricsOs !== null);
$m = $hfa->metricsOs;
check('hfa strategy', $m['strategy'] === 'SITA Standard');
check('hfa stimulus', $m['stimulus'] === 'III, White');
check('hfa duration', $m['duration_seconds'] === 332);
check('hfa MD p-value', $m['indices']['md_p_value'] === 'P<1%');
check('hfa FL text', $m['reliability']['fixation_losses'] === '2/15');
check('hfa FL pct', $m['reliability']['fixation_losses_pct'] === 13.0);
check('hfa FP', $m['reliability']['false_pos_pct'] === 4.0);
check('hfa FN', $m['reliability']['false_neg_pct'] === 41.0);
check('hfa low reliability', $hfa->isLowReliability === true && in_array('false_neg_gt_33', $hfa->warnings, true));
check('hfa GHT', $m['indices']['ght_label'] === 'Outside Normal Limits' && $hfa->classificationOs === 'outside');
check('hfa VFI', $m['indices']['vfi_pct'] === 88.0);
check('hfa MD', $m['indices']['md_db'] === -6.10);
check('hfa PSD', $m['indices']['psd_db'] === 4.20);
check('hfa comment', $hfa->technicianNotes === 'Pasien kooperatif');

echo "ALL OK\n";
