<?php

namespace App\Http\Requests\Messaging;

use App\Support\MeetingScheduling;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class OpenMeetingRequest extends FormRequest
{
    /**
     * Participation is checked against the thread in the controller, which is
     * where the conversation is resolved.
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
            /*
             * Absent means "start the call now"; a time means "invite them to
             * one later". Those are the same endpoint because they create the
             * same row — the only difference is whether anybody is in it yet.
             *
             * Any future moment, at any hour, up to the end of the day 21
             * days from today (owner, 2026-12-03; it was a year). Never in the
             * past. See App\Support\MeetingScheduling.
             */
            'scheduled_at' => ['nullable', 'date', 'after:now', 'before_or_equal:'.MeetingScheduling::latestAllowed()->toDateTimeString()],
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
            'scheduled_at.after' => 'Pick a time in the future.',
            'scheduled_at.before_or_equal' => 'Pick a date within the next '.MeetingScheduling::MAX_DAYS_AHEAD.' days.',
        ];
    }
}
