<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Digits;
use App\Modules\Shared\PlainText;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** A signed contract with its rates, for an institution that exists. */
class ContractRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (in_array($this->input('rates'), [null, []], true)) {
            throw new ApiError('rate_required', 'اكتب النسبة المتفق عليها في العقد لخدمة واحدة على الأقل.', 422);
        }

        if (is_array($this->input('contract'))) {
            $this->merge(['contract' => array_map(
                fn (mixed $value) => is_string($value) ? PlainText::normalize(Digits::toAscii($value)) : $value,
                $this->input('contract'),
            )]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        // The bounds only catch a mistyped year.
        $day = ['string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'];
        $today = Contract::day();
        $yearAhead = CarbonImmutable::parse($today)->addYearNoOverflow()->toDateString();

        return [
            'contract' => ['bail', 'required', 'array'],
            'contract.reference' => ['bail', 'required_with:contract', 'string', 'max:100', 'regex:/^\P{C}+$/Du'],
            'contract.signed_on' => ['bail', 'required_with:contract', ...$day, "before_or_equal:$today"],
            'contract.starts_on' => ['bail', 'required_with:contract', ...$day, "before_or_equal:$yearAhead"],
            'contract.ends_on' => ['bail', 'nullable', ...$day, 'after_or_equal:contract.starts_on'],
            'corrects' => ['bail', 'nullable', 'string', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'contract.*.required_with' => 'حقل :attribute مطلوب.',
            'contract.*.date_format' => 'اكتب :attribute بالسنة ثم الشهر ثم اليوم، مثل 2026-05-31.',
            'contract.signed_on.before_or_equal' => 'لا يمكن أن يكون تاريخ توقيع العقد بعد اليوم.',
            'contract.starts_on.before_or_equal' => 'يجب أن يبدأ العقد خلال سنة من اليوم. تأكد من السنة التي كتبتها.',
            'contract.ends_on.after_or_equal' => 'يجب ألا ينتهي العقد قبل بدايته.',
        ];
    }

    /** @return list<Closure> */
    public function after(): array
    {
        return [function (Validator $validator) {
            foreach (CommissionRate::errors($this->input('rates'), $this->organizationType()) as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        }];
    }

    /** @return array{reference: string, signed_on: string, starts_on: string, ends_on: ?string} */
    public function contract(): array
    {
        return $this->validated('contract') + ['ends_on' => null];
    }

    /** @return array<string, int> */
    public function rates(): array
    {
        return $this->input('rates');
    }

    protected function organizationType(): ?string
    {
        return Organization::query()->findOrFail($this->route('organization'))->type;
    }
}
