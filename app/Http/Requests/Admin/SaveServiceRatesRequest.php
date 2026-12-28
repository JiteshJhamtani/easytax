<?php

namespace App\Http\Requests\Admin;

use App\Services\ServiceRateCard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveServiceRatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array(strtoupper($this->user()->role), ['ADMIN', 'SUPER_ADMIN'], true);
    }

    /** @return array<string, mixed> */
    public function rules(ServiceRateCard $cards): array
    {
        $rows = $cards->defaults($this->route('slug'));
        $rules = [
            'revision' => 'required|integer|min:0',
            'operation' => 'required|in:draft,publish,withdraw',
        ];
        if ($this->input('operation') === 'withdraw') {
            return $rules;
        }
        abort_if($rows === [], 422);
        $required = $this->input('operation') === 'publish' ? 'required' : 'nullable';
        $rules['approved'] = 'accepted_if:operation,publish';
        $rules['rates'] = ['required', 'array:'.implode(',', array_keys($rows)), 'size:'.count($rows)];
        foreach ($rows as $key => $row) {
            $prefix = "rates.$key";
            $rules[$prefix] = ['required', 'array:fee,type,commission,sub_fee,sub_commission,through'];
            $rules["$prefix.fee"] = ['required', 'decimal:0,2', 'min:1', 'max:99999999.99'];
            $rules["$prefix.type"] = ['required', Rule::in(['flat', 'percentage'])];
            $rules["$prefix.commission"] = [$required, 'decimal:0,2', 'min:0', 'max:99999999.99'];
            $rules["$prefix.sub_fee"] = ["required_with:$prefix.sub_commission", 'nullable', 'decimal:0,2', 'min:1', 'max:99999999.99'];
            $rules["$prefix.sub_commission"] = ["required_with:$prefix.sub_fee", 'nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'];
            if (isset($row['through'])) {
                $rules["$prefix.through"] = ['required', 'integer', 'min:1', 'max:999999999998'];
            }
        }

        return $rules;
    }
}
