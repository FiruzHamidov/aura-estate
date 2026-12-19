<?php

namespace App\Http\Requests;

use App\Support\DealExchangeRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePropertyDealRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'deal_status' => 'required|in:available,deposit,sold,sold_by_owner,rented,client_denied',
            'version' => 'required|integer|min:0',
            'status_comment' => [
                'nullable',
                'string',
                'max:2000',
                Rule::requiredIf(fn () => $this->input('deal_status') === 'client_denied'),
            ],

            /**
             * =========================
             * 🟡 ЭТАП: ЗАЛОГ (deposit)
             * =========================
             */
            'buyer_full_name' => [
                'nullable',
                'string',
                'min:3',
                Rule::requiredIf(fn () => $this->input('deal_status') === 'deposit' && empty($this->input('buyer_client_id'))),
            ],
            'buyer_phone' => [
                new \App\Rules\InternationalPhoneNumber,
                'nullable',
                'string',
                'min:6',
                Rule::requiredIf(fn () => $this->input('deal_status') === 'deposit' && empty($this->input('buyer_client_id'))),
            ],
            // The deal transaction verifies the selected buyer while acquiring its write lock.
            'buyer_client_id' => ['nullable', 'integer', 'min:1'],

            'has_deposit' => ['sometimes', 'boolean', Rule::prohibitedIf(fn () => !in_array($this->input('deal_status'), ['sold', 'rented'], true))],
            'rental_security_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999.99', 'prohibited_unless:deal_status,rented'],
            'deposit_amount' => 'required_if:deal_status,deposit|numeric|min:0.01',
            'deposit_currency' => 'required_if:deal_status,deposit|in:TJS,USD',
            'deposit_received_at' => 'required_if:deal_status,deposit|date',
            'deposit_taken_at' => 'nullable|date',
            'deposit_user_id' => 'nullable|exists:users,id',

            'money_holder' => 'required_if:deal_status,deposit|in:company,agent,owner,developer,client',

            'company_expected_income' => 'required_if:deal_status,deposit|numeric|min:0',
            'company_expected_income_currency' => 'required_if:deal_status,deposit|in:TJS,USD',

            'planned_contract_signed_at' => 'required_if:deal_status,deposit|date',

            /**
             * =========================
             * 🟢 ЭТАП: ФИНАЛ СДЕЛКИ
             * =========================
             */
            'sold_at' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Dushanbe')->toDateString(), Rule::prohibitedIf(fn () => ! in_array($this->input('deal_status'), ['sold', 'sold_by_owner', 'rented'], true))],
            'actual_sale_price' => 'required_if:deal_status,sold,rented|numeric|min:0.01',
            'actual_sale_currency' => 'required_if:deal_status,sold,rented|in:TJS,USD',
            'rental_monthly_amount' => 'nullable|numeric|min:0.01|max:999999999999.99|decimal:0,2',
            'rental_contract_amount' => 'nullable|numeric|min:0.01|max:999999999999.99|decimal:0,2',
            'deal_fx_rate' => 'nullable|numeric|between:'.DealExchangeRate::MIN.','.DealExchangeRate::MAX,

            'company_commission_amount' => ['nullable', Rule::requiredIf(fn () => in_array($this->input('deal_status'), ['sold', 'rented'], true) && ! $this->has('received_commission_amount')), 'numeric', 'min:0'],
            'received_commission_amount' => 'sometimes|required|numeric|min:0|max:999999999999.99|decimal:0,2',
            'received_commission_currency' => 'required_with:received_commission_amount|in:TJS,USD',
            'company_commission_currency' => ['nullable', Rule::requiredIf(fn () => in_array($this->input('deal_status'), ['sold', 'rented'], true) && ! $this->has('received_commission_amount')), 'in:TJS,USD'],

            'money_received_at' => 'nullable|date',
            'contract_signed_at' => 'nullable|date',
            'sale_user_id' => 'nullable|exists:users,id',

            /**
             * =========================
             * 👥 АГЕНТЫ
             * =========================
             */
            'agents' => $this->input('deal_status') === 'rented' ? 'sometimes|required|array|min:1' : 'nullable|array',
            'agents.*.agent_id' => 'required|integer|exists:users,id',
            'agents.*.team' => $this->input('deal_status') === 'rented' ? 'prohibited' : 'nullable|in:sale,listing',
            'agents.*.role' => 'required|in:main,assistant,partner',
            'agents.*.commission_amount' => 'nullable|numeric|min:0|max:999999999999.99|decimal:0,2',
            'agents.*.commission_currency' => 'nullable|in:TJS,USD',
            'agents.*.paid_at' => 'nullable|date',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->has('has_deposit')) {
                foreach (['deposit_amount', 'deposit_currency', 'deposit_received_at', 'money_holder'] as $key) {
                    if ($this->boolean('has_deposit') && !$this->filled($key)) $validator->errors()->add($key, 'Заполните данные залога.');
                }
                if (!$this->boolean('has_deposit') && $this->hasAny(['deposit_amount', 'deposit_currency', 'deposit_received_at', 'deposit_taken_at', 'deposit_user_id'])) {
                    $validator->errors()->add('has_deposit', 'Для сделки без залога исключите данные залога.');
                }
            }
            $rows = $this->input('agents', []);
            if (! is_array($rows)) return;
            $teams = collect($rows)->contains(fn ($row) => is_array($row) && isset($row['team']));
            $seen = [];
            foreach ($rows as $index => $row) {
                if (! is_array($row)) continue;
                if ($teams && ! in_array($row['team'] ?? null, ['sale', 'listing'], true)) {
                    $validator->errors()->add("agents.$index.team", 'Укажите сторону участника: продажа или объект.');
                }
                if (($teams || $this->input('deal_status') === 'rented') && isset($row['commission_currency']) && $row['commission_currency'] !== 'TJS') $validator->errors()->add("agents.$index.commission_currency", 'Укажите выплаты участников в сомони (TJS).');
                $key = ($row['agent_id'] ?? '').':'.($teams ? ($row['team'] ?? '') : 'legacy');
                if (isset($seen[$key])) $validator->errors()->add("agents.$index.agent_id", 'Сотрудник уже добавлен в эту сторону сделки.');
                $seen[$key] = true;
            }
        });
    }

    public function messages(): array
    {
        return ['sold_at.before_or_equal' => 'Дата продажи не может быть в будущем.', 'sold_at.date_format' => 'Укажите корректную дату сделки.', 'sold_at.required' => 'Укажите дату сделки.', 'deal_fx_rate.between' => 'Проверьте курс: укажите количество сомони за 1 USD от '.DealExchangeRate::MIN.' до '.DealExchangeRate::MAX.'. Не указывайте сумму сделки или курс за 100 USD.'];
    }
}
