<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\HtmlSanitizer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Rich text from the web editor is cleaned before it's validated or stored. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('description'))) {
            $this->merge(['description' => HtmlSanitizer::clean($this->input('description'))]);
        }
    }

    /** 2,000 visible characters; markup doesn't count against the user. */
    public static function descriptionRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $length = HtmlSanitizer::textLength((string) $value);
            if ($length === 0) {
                $fail('The description field is required.');
            } elseif ($length > 2000) {
                $fail('The description may not be longer than 2000 characters.');
            }
        };
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:20000', self::descriptionRule()],
            'category_id' => ['required', 'uuid', 'exists:categories,id'],
            'location' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'min:-90', 'max:90'],
            'longitude' => ['required', 'numeric', 'min:-180', 'max:180'],
            'budget_hint' => ['nullable', 'numeric', 'min:500', 'max:500000'],
            'is_urgent' => ['sometimes', 'boolean'],
            'sla_minutes' => ['nullable', 'integer', 'min:15', 'max:10080'], // 15 min to 7 days
            'company_id' => ['nullable', 'uuid'],
            'photos' => ['nullable', 'array', 'max:5'],
            'photos.*' => ['image', 'mimes:jpeg,png,webp', 'max:5120'],
        ];
    }
}
