<?php

namespace App\Http\Requests\Admin;

use App\Enums\SiteContentKey;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSiteContentRequest extends FormRequest
{
    /**
     * Upper bound on any one block, so a pasted document cannot bloat a row.
     */
    private const MAX_LENGTH = 5000;

    /**
     * A legal document runs longer than a block of notes.
     */
    private const LEGAL_MAX_LENGTH = 20000;

    /**
     * Authorization is the admin route group's job (EnsureUserHasRole).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * A legal document is required: visitors read it on the landing page and
     * agree to it at sign up, so it can be edited but never left empty.
     *
     * @return array<string, array<int, ValidationRule|string>>
     */
    public function rules(): array
    {
        $rules = [];

        foreach (SiteContentKey::cases() as $key) {
            $rules[$key->value] = $key->legalDocument() === null
                ? ['nullable', 'string', 'max:'.self::MAX_LENGTH]
                : ['required', 'string', 'max:'.self::LEGAL_MAX_LENGTH];
        }

        return $rules;
    }

    /**
     * Name each block the way the screen labels it.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach (SiteContentKey::cases() as $key) {
            $attributes[$key->value] = $key->label();
        }

        return $attributes;
    }

    /**
     * Get the validated blocks keyed by name, with blanks normalised to null.
     *
     * @return array<string, string|null>
     */
    public function blocks(): array
    {
        $blocks = [];

        foreach (SiteContentKey::cases() as $key) {
            $body = $this->validated($key->value);

            // An empty textarea is stored as null rather than "", so "never
            // written" and "deliberately cleared" read the same downstream.
            $blocks[$key->value] = blank($body) ? null : $body;
        }

        return $blocks;
    }
}
