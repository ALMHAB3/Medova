<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Digits;
use App\Modules\Shared\PhoneNumber;
use Carbon\CarbonImmutable;
use Closure;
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
            'phone' => $this->phone(...),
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
            'phone' => ['bail', 'required', 'string', $this->validPhone(...)],
            'username' => ['bail', 'required', 'string', 'regex:/^[a-z][a-z0-9_]{3,29}$/D'],
            'email' => ['bail', 'nullable', 'required_if:channel,email', 'string', 'max:254', 'email:filter'],
            'password' => ['bail', 'required', 'string', 'between:10,128', $this->notGuessable(...)],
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

    private function phone(string $phone): string
    {
        try {
            return PhoneNumber::normalize($phone);
        } catch (ApiError) {
            return $phone; // The rule below reports it, together with the other fields.
        }
    }

    private function validPhone(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            PhoneNumber::normalize($value);
        } catch (ApiError $e) {
            $fail($e->getMessage());
        }
    }

    private function notGuessable(string $attribute, mixed $value, Closure $fail): void
    {
        $password = strtolower(Digits::toAscii($value));
        $phone = is_string($this->input('phone')) ? substr($this->input('phone'), -9) : '';
        $username = is_string($this->input('username')) ? $this->input('username') : '';

        // The phone may be written in groups. A shorter value is invalid, and is reported by its own rule.
        if ((strlen($phone) === 9 && str_contains(preg_replace('/[^0-9]/', '', $password), $phone))
            || (strlen($username) >= 4 && str_contains($password, $username))) {
            $fail('يجب ألا تحتوي كلمة المرور على رقم هاتفك أو اسم المستخدم.');
        }
    }
}
