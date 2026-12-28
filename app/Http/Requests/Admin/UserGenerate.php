<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;

class UserGenerate extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'generate_count' => 'nullable|integer|min:1|max:500',
            'expired_at' => 'nullable|integer',
            'plan_id' => 'nullable|integer',
            'email_prefix' => 'required_without:generate_count|nullable|string',
            'email_suffix' => 'required|string',
            'password' => 'nullable|string',
            'password_mode' => 'sometimes|required|in:random,specified',
            'plan_mode' => 'sometimes|required|in:none,trial,explicit'
        ];
    }

    protected function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $passwordMode = $this->input('password_mode');
            if (($passwordMode === 'random' && $this->filled('password')) || ($passwordMode === 'specified' && !$this->filled('password'))) {
                $validator->errors()->add('password', '密码与生成模式不一致');
            }
            $planMode = $this->input('plan_mode');
            $planId = $this->input('plan_id');
            if (($planMode === 'explicit' && (int) $planId <= 0)
                || (in_array($planMode, ['none','trial'], true) && (int) $planId !== 0)
                || (in_array($planMode, ['none','trial'], true) && $this->filled('expired_at'))) {
                $validator->errors()->add('plan_id', '套餐参数与创建模式不一致');
            }
            $prefix = $this->input('email_prefix');
            $count = (int) $this->input('generate_count', 0);
            $prefix = $this->filled('email_prefix')
                ? $prefix . ($count ? '_' . $count : '')
                : 'xxxxxx';

            $email = User::normalizeEmail($prefix . '@' . $this->input('email_suffix'));
            if (Validator::make(['email' => $email], ['email' => 'required|email:strict|max:64'])->fails()) {
                $validator->errors()->add('email_suffix', '生成邮箱格式无效或规范化后长度超过64个字符');
            }
        });
    }

    public function messages()
    {
        return [
            'generate_count.integer' => '生成数量必须为数字',
            'generate_count.max' => '生成数量最大为500个'
        ];
    }
}
