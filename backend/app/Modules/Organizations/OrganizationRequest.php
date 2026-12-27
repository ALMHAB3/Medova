<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\PersonName;
use App\Modules\Shared\PlainText;
use Illuminate\Validation\Rule;

/** A new institution, which comes only together with its contract, rates and manager. */
final class OrganizationRequest extends ContractRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        PlainText::normalizeInput($this, 'name', 'city', 'manager_name');
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['contract.ends_on'][] = 'after_or_equal:'.Contract::day();
        unset($rules['corrects']);

        return [
            'name' => PlainText::nameRules(120),
            'type' => ['bail', 'required', 'string', Rule::in(array_keys(CommissionRate::SERVICES))],
            'city' => PlainText::nameRules(60),
            'manager_phone' => ['bail', 'required', ...Contact::rules('sms')],
            'manager_name' => PersonName::fullRules(),
            'confirm_duplicate' => ['boolean:strict'],
        ] + $rules;
    }

    public function messages(): array
    {
        return ['contract.ends_on.after_or_equal' => 'لا تُضاف مؤسسة بعقد انتهى، ولا ينتهي العقد قبل بدايته.'] + parent::messages();
    }

    protected function organizationType(): ?string
    {
        return is_string($this->input('type')) ? $this->input('type') : null;
    }
}
