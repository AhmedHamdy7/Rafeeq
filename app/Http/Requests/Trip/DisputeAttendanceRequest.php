<?php

namespace App\Http\Requests\Trip;

use App\Domains\Trip\Enums\NoShowDisputeReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "That's not right" — the passenger contesting a trip they were recorded on.
 *
 * ---
 *
 * Maintainer notes:
 *
 * - The reason is REQUIRED and is free text, not a category. A reviewer settles this by
 *   reading what happened, and "I couldn't get to the car" and "she never came" would be
 *   the same category and opposite cases. A minimum length, because a dispute that says
 *   "no" gives a reviewer nothing to decide on and wastes the window it was raised in.
 * - There is no field for what the passenger thinks the status should be. A dispute
 *   records that a record is contested; letting the passenger set the value would move
 *   the same unchecked power from one party to the other.
 */
final class DisputeAttendanceRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::enum(NoShowDisputeReason::class)],
            'note' => ['nullable', 'string', 'min:5', 'max:255', 'required_if:reason,'.NoShowDisputeReason::SomethingElse->value],
        ];
    }
}
