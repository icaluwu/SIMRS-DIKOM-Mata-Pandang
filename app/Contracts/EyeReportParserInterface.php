<?php

namespace App\Contracts;

use App\Data\EyeExamPayload;
use App\Enums\EyeModality;

interface EyeReportParserInterface
{
    public function modality(): EyeModality;

    /** @throws \RuntimeException bila teks tidak dapat diekstrak */
    public function parse(string $text): EyeExamPayload;

    /**
     * Definisi field form dinamis untuk UI verifikasi (mengikuti schema_driver alat).
     *
     * @return list<array{path: string, label: string, unit: ?string, type: 'int'|'float'|'string'|'bool', group: string}>
     */
    public function fields(): array;
}
