<?php

namespace App\Modules\Accounts;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Normalizer;

/** A person's name or one part of it: letters of one script, 2 to 50 in a part, with single spaces, hyphens or apostrophes inside. */
final class PersonName implements ValidationRule
{
    private const SCRIPTS = ['Arabic', 'Latin', 'Tifinagh'];

    public function __construct(private readonly int $max = 50) {}

    /** @return list<mixed> for the whole name in one field, as colleagues and patients see that of staff */
    public static function fullRules(): array
    {
        return ['bail', 'required', 'string', 'max:120', new self(120)];
    }

    /**
     * Gives the same name one spelling: letters that only look different (presentation forms, mathematical letters)
     * become the ordinary ones, and tatweel, which only stretches a word, goes. Nothing else is changed.
     */
    public static function normalize(string $name): string
    {
        $name = str_replace("\u{0640}", '', Normalizer::normalize($name, Normalizer::FORM_KC));

        return Normalizer::normalize($name, Normalizer::FORM_C); // Again: a mark may now follow its letter.
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $letters = preg_match_all('/\p{L}/u', $value);

        if ($letters < 2 || $letters > $this->max) {
            $fail("يجب أن يكون عدد حروف :attribute بين 2 و $this->max.");
        } elseif (! $this->isOneScript($value)) {
            $fail('اكتب :attribute بالحروف فقط، وبلغة واحدة.');
        }
    }

    private function isOneScript(string $name): bool
    {
        foreach (self::SCRIPTS as $script) {
            $word = "(?:(?=\p{L})\p{{$script}}(?:(?=\p{Mn})[\p{{$script}}\p{Inherited}\p{Common}]){0,3}+)++";

            if (preg_match("/^$word(?:[ '’-]$word)*+$/Du", $name)) {
                return true;
            }
        }

        return false;
    }
}
