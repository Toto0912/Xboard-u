<?php

namespace App\Services;

use App\Contracts\PaymentAttemptInterface;
use App\Contracts\PaymentQuoteCurrencyInterface;
use App\Exceptions\ApiException;
use App\Models\Payment;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\HookManager;
use App\Support\SecretMask;

class PaymentService
{
    public const CORE_PAYMENT_METHODS = ['EPay', 'AlipayF2F', 'BTCPay', 'CoinPayments', 'MGate'];

    public $method;
    protected $config;
    protected $payment;
    protected $pluginManager;
    protected ?string $configuredMethod = null;

    public function __construct($method, $id = NULL, $uuid = NULL)
    {
        $this->method = $method;
        $this->pluginManager = app(PluginManager::class);

        if ($method === 'temp') {
            return;
        }

        if ($id) {
            $paymentModel = Payment::find($id);
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }
        if ($uuid) {
            $paymentModel = Payment::query()->useWritePdo()->where('uuid', $uuid)->first();
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }

        $this->config = [];
        if (isset($payment)) {
            $this->configuredMethod = $payment['payment'];
            $this->config = is_string($payment['config']) ? json_decode($payment['config'], true) : $payment['config'];
            if (!is_array($this->config)) {
                throw new ApiException('invalid payment config');
            }
            $this->config['enable'] = $payment['enable'];
            $this->config['id'] = $payment['id'];
            $this->config['uuid'] = $payment['uuid'];
            $this->config['notify_domain'] = $payment['notify_domain'] ?? '';
        }

        $paymentMethods = $this->getAvailablePaymentMethods();
        $this->method = self::resolvePaymentMethod((string) $this->method, array_keys($paymentMethods));
        if (isset($paymentMethods[$this->method])) {
            $pluginCode = $paymentMethods[$this->method]['plugin_code'];
            $paymentPlugins = $this->pluginManager->getEnabledPaymentPlugins();
            foreach ($paymentPlugins as $plugin) {
                if ($plugin->getPluginCode() === $pluginCode) {
                    $this->payment = clone $plugin;
                    $this->payment->setConfig($this->config);
                    return;
                }
            }
        }

        throw new ApiException('payment method is unavailable');
    }

    public function notify($params)
    {
        // Forms may preview another plugin; callbacks must use the configured verifier.
        if ($this->configuredMethod !== null
            && self::paymentMethodKey($this->configuredMethod) !== self::paymentMethodKey((string) $this->method)) {
            throw new ApiException('payment method mismatch');
        }
        return $this->payment->notify($params);
    }

    /**
     * Resolve legacy gateway identifiers (e.g. "epay", "alipay_f2f") to the
     * canonical method name registered by the plugin.
     */
    public static function resolvePaymentMethod(string $method, ?array $candidates = null): string
    {
        $needle = self::paymentMethodKey($method);
        if ($needle === '') {
            return $method;
        }
        $candidates ??= array_values(array_unique(array_merge(
            self::getAllPaymentMethodNames(),
            self::CORE_PAYMENT_METHODS
        )));
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && self::paymentMethodKey($candidate) === $needle) {
                return $candidate;
            }
        }
        return $method;
    }

    private static function paymentMethodKey(string $method): string
    {
        return strtolower((string) preg_replace('/[\s_-]+/', '', trim($method)));
    }

    public function isEnabled(): bool
    {
        return (bool) $this->config['enable'];
    }

    public function paymentId(): int
    {
        return $this->config['id'];
    }

    public function supportsAttemptReferences(): bool
    {
        return $this->payment instanceof PaymentAttemptInterface;
    }

    public function quoteCurrency(): ?string
    {
        return $this->payment instanceof PaymentQuoteCurrencyInterface ? $this->payment->quoteCurrency() : null;
    }

    private static function normalizedOrigin(mixed $value, bool $strict = true): ?string
    {
        if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\\\\]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || ($strict && (isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)))) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        return $scheme.'://'.strtolower($parts['host'])
            .($port && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) ? ':'.$port : '');
    }

    private static function returnUrl(array $order): string
    {
        $path = '/#/order/'.$order['trade_no'];
        // Calls which do not send the new origin retain the legacy return behavior.
        if (!array_key_exists('frontend_origin', $order) || $order['frontend_origin'] === null) {
            return source_base_url($path);
        }
        $site = self::normalizedOrigin(admin_setting('app_url'), false);
        $allowed = array_filter(array_merge([$site], array_map(
            fn ($origin) => self::normalizedOrigin(trim($origin)),
            explode(',', (string) config('app.payment_return_origins', ''))
        )));
        $origin = self::normalizedOrigin($order['frontend_origin']);
        if ($origin && in_array($origin, $allowed, true)) {
            return $origin.$path;
        }
        // Never reflect an untrusted body/header origin for new clients.
        return ($site ?? request()->getSchemeAndHttpHost()).$path;
    }

    public function pay($order)
    {
        // custom notify domain name
        $notifyUrl = url("/api/v1/guest/payment/notify/{$this->method}/{$this->config['uuid']}");
        if ($this->config['notify_domain']) {
            $parseUrl = parse_url($notifyUrl);
            $notifyUrl = rtrim($this->config['notify_domain'], '/') . $parseUrl['path'];
        }

        $payload = [
            'notify_url' => $notifyUrl,
            'return_url' => self::returnUrl($order),
            'trade_no' => $order['merchant_reference'] ?? $order['trade_no'],
            'order_trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'user_id' => $order['user_id'],
            'stripe_token' => $order['stripe_token']
        ];
        if (isset($order['quote_currency'])) {
            $payload['quote_currency'] = $order['quote_currency'];
        }
        $result = $this->payment->pay($payload);
        if ((int) ($result['type'] ?? -1) === 1) {
            $url = $result['data'] ?? null;
            $parts = is_string($url) ? parse_url($url) : false;
            if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
                || preg_match('/[\\x00-\\x20\\\\\\\\]/', $url)) {
                throw new ApiException(__('Invalid payment link'));
            }
        }
        return $result;
    }

    public function form()
    {
        $form = $this->payment->form();
        $result = [];
        foreach ($form as $key => $field) {
            $result[$key] = [
                'type' => $field['type'],
                'label' => $field['label'] ?? '',
                'placeholder' => $field['placeholder'] ?? '',
                'description' => $field['description'] ?? '',
                'value' => SecretMask::maskIfSensitive((string) $key, $this->config[$key] ?? $field['default'] ?? ''),
                'options' => $field['select_options'] ?? $field['options'] ?? []
            ];
        }
        return $result;
    }

    /**
     * 获取所有可用的支付方式
     */
    public function getAvailablePaymentMethods(): array
    {
        $methods = [];

        $methods = HookManager::filter('available_payment_methods', $methods);

        return $methods;
    }

    /**
     * 获取所有支付方式名称列表（用于管理后台）
     */
    public static function getAllPaymentMethodNames(): array
    {
        $pluginManager = app(PluginManager::class);
        $pluginManager->initializeEnabledPlugins();

        $instance = new self('temp');
        $methods = $instance->getAvailablePaymentMethods();

        return array_keys($methods);
    }
}
