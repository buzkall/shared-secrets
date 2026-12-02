<?php

namespace Arzcode\SharedSecrets\Support;

use BackedEnum;
use Filament\Support\Contracts\HasLabel;

class Enums
{
    /**
     * Each case's value with its getLabel() when it implements HasLabel, its
     * case name otherwise.
     *
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, string>
     */
    public static function options(string $enum): array
    {
        $options = [];

        foreach ($enum::cases() as $case) {
            $label = $case instanceof HasLabel ? $case->getLabel() : null;

            $options[(string)$case->value] = is_string($label) && filled($label) ? $label : $case->name;
        }

        return $options;
    }
}
