<?php

namespace App\Enums;

enum ExamStatus: string
{
    case Draft = 'draft';
    case NeedsReview = 'needs_review';
    case Verified = 'verified';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft Autofill',
            self::NeedsReview => 'Perlu Review',
            self::Verified => 'Terverifikasi',
            self::Failed => 'Gagal Parse',
        };
    }

    /** Kelas Tailwind badge status (tema RSPAD). */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Draft => 'bg-slate-100 text-slate-700 border-slate-200',
            self::NeedsReview => 'bg-amber-50 text-amber-700 border-amber-200',
            self::Verified => 'bg-green-50 text-green-700 border-green-200',
            self::Failed => 'bg-red-50 text-red-700 border-red-200',
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Verified;
    }
}
