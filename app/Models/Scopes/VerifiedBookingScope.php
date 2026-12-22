<?php

namespace App\Models\Scopes;

use App\Models\Appointment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Keeps a website booking away from the venue until its phone number is verified: every list, calendar, count, report,
 * reminder and search of appointments skips a booking that is waiting for its code (or never got it). Only the patient's
 * own pages, the verification itself and the checks that keep its time held remove this scope.
 *
 * @implements Scope<Appointment>
 */
class VerifiedBookingScope implements Scope
{
    /**
     * @param  Builder<Appointment>  $builder
     * @param  Appointment  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($model->qualifyColumn('verification_expires_at'));
    }
}
