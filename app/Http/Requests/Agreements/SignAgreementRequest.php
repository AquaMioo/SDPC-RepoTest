<?php

namespace App\Http\Requests\Agreements;

use App\Models\Agreement;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SignAgreementRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $agreement = $this->route('agreement');

        return $agreement instanceof Agreement && Gate::allows('sign', $agreement);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $agreement = $this->route('agreement');

        /* The statements that go with the wording this agreement is in. */
        $statements = $agreement instanceof Agreement
            ? $agreement->template->acknowledgements()
            : [];

        return [
            /*
             * No signed_name any more (2026-11-30). The signature is the
             * signed-in account's registered name, which
             * AgreementSignatureController reads from the account itself; a
             * name posted from the browser is ignored, so nobody can sign as
             * somebody else by editing the form.
             */
            'acknowledgements' => ['required', 'array'],
            'acknowledgements.*' => [
                'required',
                'string',
                Rule::in(array_keys($statements)),
            ],
        ];
    }

    /**
     * Get the acknowledgement keys the signatory ticked.
     *
     * @return list<string>
     */
    public function acknowledgements(): array
    {
        /** @var list<string> $acknowledgements */
        $acknowledgements = array_values(array_unique($this->array('acknowledgements')));

        return $acknowledgements;
    }
}
