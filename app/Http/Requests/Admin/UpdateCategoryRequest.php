<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-categories') ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique('categories')->ignore($this->route('category'))],
            'meta_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'meta_keyword' => ['sometimes', 'nullable', 'string', 'max:65535'],
            'meta_description' => ['sometimes', 'nullable', 'string', 'max:65535'],
            'description' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', 'boolean'],
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:2048'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slug.regex' => 'The slug must contain lowercase letters, numbers, and single hyphens between words.',
            '_method.unparsed_multipart' => 'Send form-data updates using POST with _method set to PUT or PATCH, or send a JSON body with PUT or PATCH.',
        ];
    }

    /**
     * PHP does not parse form-data sent with PUT or PATCH, so its fields would be silently ignored.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->getRealMethod() !== 'POST'
                    && str_starts_with(strtolower($this->header('Content-Type', '')), 'multipart/form-data')) {
                    $validator->errors()->add('_method', $this->messages()['_method.unparsed_multipart']);
                }
            },
        ];
    }
}
