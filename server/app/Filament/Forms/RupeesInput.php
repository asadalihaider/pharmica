<?php

namespace App\Filament\Forms;

use App\Modules\Ledger\Rupees;
use Filament\Forms\Components\TextInput;

/** A field for an amount typed in rupees, with commas or without (Q-264); read it with `paisa()`. */
final class RupeesInput
{
    public static function make(string $name): TextInput
    {
        return TextInput::make($name)->prefix('Rs')->inputMode('decimal')
            ->regex(Rupees::PATTERN)
            ->validationMessages(['regex' => 'Type an amount in rupees, for example 1290.50.']);
    }

    /** A validated field's amount in paisa; 0 for blank. */
    public static function paisa(mixed $value): int
    {
        return Rupees::toPaisa((string) $value) ?? 0;
    }
}
