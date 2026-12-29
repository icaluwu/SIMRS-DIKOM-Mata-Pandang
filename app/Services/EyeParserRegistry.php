<?php

namespace App\Services;

use App\Contracts\EyeReportParserInterface;
use App\Services\Parsers\HeidelbergOctParser;
use App\Services\Parsers\ZeissHfaParser;
use InvalidArgumentException;

class EyeParserRegistry
{
    /** @param list<EyeReportParserInterface> $parsers */
    public function __construct(private readonly array $parsers = []) {}

    public static function default(): self
    {
        return new self([new HeidelbergOctParser, new ZeissHfaParser]);
    }

    public function for(string $schemaDriver): EyeReportParserInterface
    {
        if ($this->parsers === []) {
            return self::default()->for($schemaDriver);
        }

        foreach ($this->parsers as $parser) {
            if ($this->driverOf($parser) === $schemaDriver) {
                return $parser;
            }
        }

        throw new InvalidArgumentException("Parser tidak ditemukan untuk schema_driver: {$schemaDriver}");
    }

    private function driverOf(EyeReportParserInterface $parser): string
    {
        return match (true) {
            $parser instanceof HeidelbergOctParser => 'heidelberg_oct',
            $parser instanceof ZeissHfaParser => 'zeiss_hfa',
            default => strtolower($parser->modality()->value),
        };
    }
}
