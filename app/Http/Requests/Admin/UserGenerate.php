<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;

class UserGenerate extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (!$this->has('password_mode')) {
            $this->merge([
                'password_mode' => $this->filled('password') ? 'specified' : 'random',
            ]);
        }
    }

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
            'email_prefix' => 'required_without:generate_count|nullable|string|max:64',
            'email_suffix' => 'required|string|max:255',
            'password' => 'required_if:password_mode,specified|nullable|string|min:8|max:128',
            'password_mode' => 'required|in:random,specified',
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
            'generate_count.max' => '生成数量最大为500个',
            'password_mode.required' => '请选择密码生成方式',
            'password.required_if' => '指定密码时密码不能为空',
            'password.min' => '密码长度最小8位',
            'plan_mode.required' => '请选择套餐模式',
        ];
    }
}
