<?php

namespace App\Http\Requests\Messaging;

use App\Support\MeetingScheduling;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new time for a call booked on a thread.
 *
 * The same window as booking one (OpenMeetingRequest): in the future, and at
 * most 21 days ahead (App\Support\MeetingScheduling). Participation and the meeting's own state are checked by
 * MeetingController::reschedule, where the meeting is resolved.
 */
class RescheduleMeetingRequest extends FormRequest
{
    /**
     * Participation is checked against the meeting's thread in the controller.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'scheduled_at' => ['required', 'date', 'after:now', 'before_or_equal:'.MeetingScheduling::latestAllowed()->toDateTimeString()],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'scheduled_at.required' => 'Pick the new time for the call.',
            'scheduled_at.after' => 'Pick a time in the future.',
            'scheduled_at.before_or_equal' => 'Pick a date within the next '.MeetingScheduling::MAX_DAYS_AHEAD.' days.',
        ];
    }
}
