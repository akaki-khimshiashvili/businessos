<?php

namespace App\Http\Requests\Concerns;

use App\Support\Money;
use App\Support\Tenancy\CurrentShop;

/**
 * Money screens are owner-only. Also turns typed GEL amounts into tetri before validation.
 */
trait AuthorizesFinancials
{
    public function authorize(): bool
    {
        $shop = app(CurrentShop::class)->get();

        return $shop !== null && ($this->user()?->can('viewFinancials', $shop) ?? false);
    }

    protected function convertAmountToTetri(string $field = 'amount'): void
    {
        $value = $this->input($field);

        if (is_string($value) && trim($value) !== '') {
            $this->merge([$field => Money::parse($value) ?? $value]);
        }
    }
}
