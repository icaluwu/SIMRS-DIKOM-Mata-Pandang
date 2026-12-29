<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Smalot\PdfParser\Parser as PdfParser;

/**
 * Titik ekstraksi teks dari file laporan. OCR gambar (JPG/PNG) belum didukung:
 * tambahkan Tesseract/vision di sini bila diperlukan, pemanggil tidak berubah.
 */
class EyeTextExtractor
{
    public function extract(string $relativePath, string $disk = 'local'): string
    {
        $path = Storage::disk($disk)->path($relativePath);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'pdf' => $this->fromPdf($path),
            'txt' => (string) file_get_contents($path),
            'jpg', 'jpeg', 'png' => throw new RuntimeException(
                'File gambar memerlukan OCR yang belum dikonfigurasi; isi form secara manual.'
            ),
            default => throw new RuntimeException("Format file tidak didukung: .{$ext}"),
        };
    }

    private function fromPdf(string $path): string
    {
        $text = (new PdfParser)->parseFile($path)->getText();
        if (trim($text) === '') {
            throw new RuntimeException('PDF tidak memiliki lapisan teks (kemungkinan hasil scan gambar).');
        }

        return $text;
    }
}
