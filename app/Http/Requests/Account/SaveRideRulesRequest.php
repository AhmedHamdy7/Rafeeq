<?php

namespace App\Http\Requests\Account;

use App\Domains\Commute\Support\RideRules;
use Illuminate\Foundation\Http\FormRequest;

final class SaveRideRulesRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = RideRules::validation('rules');
        unset($rules['rules']);

        return [
            'whoCanRide' => $rules['rules.whoCanRide'],
            'noSmoking' => $rules['rules.noSmoking'],
            'acOn' => $rules['rules.acOn'],
            'quiet' => $rules['rules.quiet'],
            'smallBags' => $rules['rules.smallBags'],
        ];
    }
}
