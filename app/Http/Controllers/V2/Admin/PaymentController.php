<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Support\SecretMask;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function getPaymentMethods()
    {
        $methods = [];

        $pluginMethods = PaymentService::getAllPaymentMethodNames();
        $methods = array_merge($methods, $pluginMethods);

        return $this->success(array_unique($methods));
    }

    public function fetch()
    {
        $payments = Payment::orderBy('sort', 'ASC')->get()->makeVisible('config');
        foreach ($payments as $k => $v) {
            $v->payment = $this->normalizePaymentMethod((string) $v->payment);
            $v->config = SecretMask::maskConfig(is_array($v->config) ? $v->config : []);
            $notifyUrl = url("/api/v1/guest/payment/notify/{$v->payment}/{$v->uuid}");
            if ($v->notify_domain) {
                $parseUrl = parse_url($notifyUrl);
                $notifyUrl = rtrim($v->notify_domain, '/') . $parseUrl['path'];
            }
            $payments[$k]['notify_url'] = $notifyUrl;
        }
        return $this->success($payments);
    }

    public function getPaymentForm(Request $request)
    {
        $method = $request->input('payment');
        if (!is_string($method) || trim($method) === '') {
            return $this->fail([400, '支付方式不存在或未启用']);
        }
        $method = $this->normalizePaymentMethod($method);
        $rawId = $request->input('id');
        $id = null;
        if (!$this->isBlankId($rawId)) {
            $id = $this->positiveIntInput($rawId);
            if ($id === null) {
                return $this->fail([400, '支付方式不存在或未启用']);
            }
        }
        try {
            $paymentService = new PaymentService($method, $id);
            return $this->success(collect($paymentService->form()));
        } catch (\Throwable $e) {
            return $this->fail([400, '支付方式不存在或未启用']);
        }
    }

    public function show(Request $request)
    {
        $id = $this->positiveIntInput($request->input('id'));
        if ($id === null) {
            return $this->fail([400202, '支付方式不存在']);
        }
        return DB::transaction(function () use ($id) {
            $payment = Payment::lockForUpdate()->find($id);
            if (!$payment) {
                return $this->fail([400202, '支付方式不存在']);
            }
            $payment->enable = !$payment->enable;
            if (!$payment->save()) {
                return $this->fail([500, '保存失败']);
            }
            return $this->success(true);
        }, 3);
    }

    public function save(Request $request)
    {
        if (!admin_setting('app_url')) {
            return $this->fail([400, '请在站点配置中配置站点地址']);
        }
        $params = $request->validate([
            'name' => 'required|string|max:255',
            'icon' => 'nullable|string',
            'payment' => 'required|string|max:16',
            'config' => 'required',
            'notify_domain' => 'nullable|url|max:128',
            'handling_fee_fixed' => 'nullable|integer|min:0|max:2147483647',
            'handling_fee_percent' => 'nullable|numeric|between:0,100'
        ], [
            'name.required' => '显示名称不能为空',
            'name.string' => '显示名称格式有误',
            'name.max' => '显示名称不能超过255个字符',
            'icon.string' => '图标格式有误',
            'payment.required' => '网关参数不能为空',
            'payment.string' => '网关参数格式有误',
            'payment.max' => '网关参数格式有误',
            'config.required' => '配置参数不能为空',
            'notify_domain.url' => '自定义通知域名格式有误',
            'notify_domain.max' => '自定义通知域名不能超过128个字符',
            'handling_fee_fixed.integer' => '固定手续费格式有误',
            'handling_fee_fixed.max' => '固定手续费数值过大',
            'handling_fee_percent.between' => '百分比手续费范围须在0-100之间'
        ]);
        $config = $params['config'];
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (!is_array($config)) {
            return $this->fail([422, '配置参数格式有误']);
        }
        $params['config'] = $config;
        $params['payment'] = $this->normalizePaymentMethod($params['payment']);
        $containsMaskedSecret = $this->configContainsMaskedSecret($config);
        if (array_key_exists('notify_domain', $params) && $params['notify_domain'] !== null) {
            $domain = $this->normalizeNotifyDomain($params['notify_domain']);
            if ($domain === null) {
                return $this->fail([422, '自定义通知域名格式有误']);
            }
            $params['notify_domain'] = $domain;
        }
        $rawId = $request->input('id');
        if (!$this->isBlankId($rawId)) {
            $id = $this->positiveIntInput($rawId);
            if ($id === null) {
                return $this->fail([400202, '支付方式不存在']);
            }
            if (!in_array($params['payment'], $this->availablePaymentMethods(), true)) {
                return $this->fail([422, '不支持的支付方式']);
            }
            try {
                return DB::transaction(function () use ($id, $params, $config) {
                    $payment = Payment::lockForUpdate()->find($id);
                    if (!$payment) {
                        return $this->fail([400202, '支付方式不存在']);
                    }
                    $params['config'] = $this->mergeMaskedSecrets($config, is_array($payment->config) ? $payment->config : []);
                    if (!$payment->update($params)) {
                        throw new \RuntimeException('Payment update failed.');
                    }
                    return $this->success(true);
                }, 3);
            } catch (\Throwable $e) {
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }
        if (!in_array($params['payment'], $this->availablePaymentMethods(), true)) {
            return $this->fail([422, '不支持的支付方式']);
        }
        if ($containsMaskedSecret) {
            $params['config'] = $this->mergeMaskedSecrets($config, []);
        }
        $params['uuid'] = Helper::randomChar(8);
        try {
            if (!Payment::create($params)) {
                return $this->fail([500, '保存失败']);
            }
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $id = $this->positiveIntInput($request->input('id'));
        if ($id === null) {
            return $this->fail([400202, '支付方式不存在']);
        }
        try {
            return DB::transaction(function () use ($id) {
                $payment = Payment::lockForUpdate()->find($id);
                if (!$payment) {
                    return $this->fail([400202, '支付方式不存在']);
                }
                if (!$payment->delete()) {
                    return $this->fail([500, '删除失败']);
                }
                return $this->success(true);
            }, 3);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array|list',
            'ids.*' => 'integer|min:1|distinct'
        ], [
            'ids.required' => '参数有误',
            'ids.array' => '参数有误',
            'ids.list' => '参数有误',
            'ids.*.integer' => '参数有误',
            'ids.*.min' => '参数有误',
            'ids.*.distinct' => '参数有误'
        ]);
        try {
            DB::transaction(function () use ($params) {
                foreach ($params['ids'] as $k => $v) {
                    $payment = Payment::lockForUpdate()->find($v);
                    if (!$payment || !$payment->update(['sort' => $k + 1])) {
                        throw new \RuntimeException('payment sort failed');
                    }
                }
            }, 3);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    private function availablePaymentMethods(): array
    {
        return array_values(array_unique(array_merge(
            PaymentService::getAllPaymentMethodNames(),
            PaymentService::CORE_PAYMENT_METHODS
        )));
    }

    private function normalizePaymentMethod(string $method): string
    {
        return PaymentService::resolvePaymentMethod($method, $this->availablePaymentMethods());
    }

    private function configContainsMaskedSecret(array $config): bool
    {
        foreach ($config as $value) {
            if (SecretMask::isMasked($value)) {
                return true;
            }
        }
        return false;
    }

    private function mergeMaskedSecrets(array $config, array $existing): array
    {
        foreach ($config as $key => $value) {
            if (!SecretMask::isMasked($value)) {
                continue;
            }
            if (array_key_exists($key, $existing)) {
                $config[$key] = $existing[$key];
            } else {
                unset($config[$key]);
            }
        }
        return $config;
    }

    private function normalizeNotifyDomain(string $domain): ?string
    {
        $domain = trim($domain);
        if ($domain === '') {
            return null;
        }
        $parts = parse_url($domain);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        return rtrim($domain, '/');
    }

    private function isBlankId(mixed $value): bool
    {
        return $value === null || $value === '' || $value === 0 || $value === '0';
    }

    private function positiveIntInput(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            $value = (int) $value;
            return $value > 0 ? $value : null;
        }
        return null;
    }
}
