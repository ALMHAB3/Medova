<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Digits;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class RegisterRequest extends FormRequest
{
    /** Laravel has already trimmed everything but the password. */
    protected function prepareForValidation(): void
    {
        $clean = [
            'first_name' => PersonName::normalize(...),
            'father_name' => PersonName::normalize(...),
            'family_name' => PersonName::normalize(...),
            'birth_date' => Digits::toAscii(...),
            'phone' => fn (string $phone) => Contact::normalize('sms', $phone),
            'username' => strtolower(...),
            'email' => strtolower(...),
            'device_id' => strtolower(...),
        ];

        foreach ($clean as $field => $change) {
            if (is_string($this->input($field))) {
                $this->merge([$field => $change($this->input($field))]);
            }
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $name = ['bail', 'required', 'string', new PersonName];
        $youngest = CarbonImmutable::now('Africa/Tripoli')->subYearsNoOverflow($this->minimumAge())->toDateString();

        return [
            'first_name' => $name,
            'father_name' => $name,
            'family_name' => $name,
            'birth_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', "before_or_equal:$youngest"],
            'sex' => ['bail', 'required', 'string', 'in:male,female'],
            'phone' => ['bail', 'required', ...Contact::rules('sms')],
            'username' => ['bail', 'required', 'string', 'regex:/^[a-z][a-z0-9_]{3,29}$/D'],
            'email' => ['bail', 'nullable', 'required_if:channel,email', ...Contact::rules('email')],
            'password' => Passwords::rules($this->text('phone'), $this->text('username')),
            'channel' => ['bail', 'required', 'string', 'in:sms,email'],
            'device_id' => ['bail', 'required', 'string', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'birth_date.before_or_equal' => "يجب أن يكون عمرك {$this->minimumAge()} سنة أو أكثر لإنشاء حساب.",
            'birth_date.date_format' => 'اكتب تاريخ الميلاد بالسنة ثم الشهر ثم اليوم، مثل 1990-05-31.',
            'birth_date.after_or_equal' => 'تاريخ الميلاد غير صحيح.',
            'email.required_if' => 'اكتب بريدك الإلكتروني ليصلك الرمز عليه.',
            'username.regex' => 'اكتب اسم المستخدم بحروف إنجليزية وأرقام، من 4 إلى 30، ويبدأ بحرف.',
        ];
    }

    private function minimumAge(): int
    {
        return config('medova.accounts.minimum_age');
    }

    private function text(string $field): ?string
    {
        return is_string($this->input($field)) ? $this->input($field) : null;
    }
}
