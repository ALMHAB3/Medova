<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Contact;
use App\Modules\Shared\PlainText;
use Illuminate\Validation\Rule;

/** A new institution, which comes only together with its contract, rates and manager. */
final class OrganizationRequest extends ContractRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        foreach (['name', 'city'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => PlainText::normalize($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        $text = ['bail', 'required', 'string', 'min:2', 'regex:/^(?=.*\p{L})\P{C}+$/Du'];

        return [
            'name' => [...$text, 'max:120'],
            'type' => ['bail', 'required', 'string', Rule::in(array_keys(CommissionRate::SERVICES))],
            'city' => [...$text, 'max:60'],
            'manager_phone' => ['bail', 'required', ...Contact::rules('sms')],
            'confirm_duplicate' => ['boolean:strict'],
        ] + parent::rules();
    }

    protected function organizationType(): ?string
    {
        return is_string($this->input('type')) ? $this->input('type') : null;
    }
}
