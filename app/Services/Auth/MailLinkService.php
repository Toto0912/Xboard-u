<?php

namespace App\Services\Auth;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

class MailLinkService
{
    /**
     * 处理邮件链接登录逻辑
     *
     * @param string $email 用户邮箱
     * @param string|null $redirect 重定向地址
     * @return array 返回处理结果
     */
    public function handleMailLink(string $email, ?string $redirect = null, ?bool $expectedAdmin = null, ?string $ip = null): array
    {
        $email = User::normalizeEmail($email);

        if (!(int) admin_setting('login_with_mail_link_enable')) {
            return [false, [404, null]];
        }

        if (Cache::get(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $email))) {
            return [false, [429, __('Sending frequently, please try again later')]];
        }

        $user = User::byEmail($email)->first();
        if (!$user || $user->banned || ($expectedAdmin !== null && (bool) $user->is_admin !== $expectedAdmin)) {
            return [true, true]; // 成功但用户不存在，保护用户隐私
        }

        if (!Cache::add(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $email), time(), 60)) {
            return [false, [429, __('Sending frequently, please try again later')]];
        }
        if (!MailSendBudget::reserve($email, $ip)) {
            Cache::forget(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $email));
            return [false, [429, __('Sending frequently, please try again later')]];
        }
        $ticket = LoginTicket::issue($user, 300);
        Cache::put('mail_login_latest:' . $user->id, $ticket, 300);
        $redirectUrl = LoginTicket::loginPath($ticket, $redirect);
        if (admin_setting('app_url')) {
            $link = admin_setting('app_url') . $redirectUrl;
        } else {
            $link = url($redirectUrl);
        }

        $this->sendMailLinkEmail($user, $link, $ticket);

        return [true, true];
    }

    /**
     * 发送邮件链接登录邮件
     *
     * @param User $user 用户对象
     * @param string $link 登录链接
     * @return void
     */
    private function sendMailLinkEmail(User $user, string $link, string $ticket): void
    {
        SendEmailJob::dispatch([
            'email' => $user->email,
            'subject' => __('Login to :name', [
                'name' => admin_setting('app_name', 'XBoard')
            ]),
            'template_name' => 'mailLogin',
            'challenge' => ['type' => 'mail_link', 'ticket' => $ticket],
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'link' => $link,
                'url' => admin_setting('app_url')
            ]
        ]);
    }

    /**
     * 处理Token登录
     * 
     * @param string $token 登录令牌
     * @return int|null 用户ID或null
     */
    public function handleTokenLogin(string $token): ?int
    {
        return LoginTicket::consume($token)?->getKey();
    }
}