<?php

namespace App\Support;

use Illuminate\Translation\Translator;

/**
 * The app's translator, with dates put into their Georgian form after they are placed in a sentence.
 */
class GeorgianTranslator extends Translator
{
    /**
     * @param  string  $line
     * @param  array<string, mixed>  $replace
     * @return string
     */
    protected function makeReplacements($line, array $replace)
    {
        return GeorgianDates::inflect(parent::makeReplacements($line, $replace));
    }
}
