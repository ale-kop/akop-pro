<?php

namespace App\Http\Requests\Organization;

use Illuminate\Foundation\Http\FormRequest;

class UpdateHistoryImportRequest extends FormRequest
{
    /**
     * `required`: the control is a pair of radios, unchecked until a decision
     * is on record, and `/organizacao` offers them to an organization that
     * never decided. An empty Salvar there must not record a "não importar"
     * nobody chose — "never asked" and "chose not to import" both store false,
     * and only `import_whatsapp_history_decided_at` tells them apart.
     */
    public function rules(): array
    {
        return [
            'import_whatsapp_history' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'import_whatsapp_history.required' => 'Escolha se as conversas antigas devem ser importadas.',
        ];
    }

    public function attributes(): array
    {
        return [
            'import_whatsapp_history' => 'importação do histórico',
        ];
    }
}
