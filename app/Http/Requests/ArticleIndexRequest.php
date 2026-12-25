<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

final class ArticleIndexRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'q' => ['bail', 'nullable', 'string', 'encoding:UTF-8', 'max:100', 'not_regex:/\x00/'],
            'page' => ['bail', 'sometimes', 'required', 'integer', 'min:1'],
            'per_page' => ['bail', 'sometimes', 'required', 'integer', 'between:1,50'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'q.max' => 'Сократите запрос до 100 символов.',
            'q.*' => 'Введите текст для поиска.',
            'page.*' => 'Номер страницы должен быть целым числом от 1.',
            'per_page.*' => 'Укажите от 1 до 50 статей на странице.',
        ];
    }

    /** Represent an empty search as a catalogue request. */
    public function term(): string
    {
        return $this->validated('q') ?? '';
    }

    /** @return array<string, string|int> */
    public function filters(): array
    {
        return array_filter($this->validated(), fn ($value) => $value !== null);
    }

    /** Preserve invalid search text without redirecting back to the same URL. */
    protected function failedValidation(Validator $validator): void
    {
        if ($this->is('api/*')) {
            parent::failedValidation($validator);
        }

        throw new HttpResponseException(response()->view('articles.index', [
            'query' => is_string($this->query('q')) ? $this->query('q') : '',
            'filters' => array_intersect_key($validator->valid(), ['per_page' => true]),
            'error' => $validator->errors()->first(),
        ], 422));
    }
}
