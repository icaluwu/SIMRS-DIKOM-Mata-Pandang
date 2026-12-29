<?php

namespace App\Enums;

enum EyeModality: string
{
    case OCT_RNFL = 'OCT_RNFL';
    case VISUAL_FIELD = 'VISUAL_FIELD';

    public function label(): string
    {
        return match ($this) {
            self::OCT_RNFL => 'OCT RNFL',
            self::VISUAL_FIELD => 'Visual Field',
        };
    }
}
