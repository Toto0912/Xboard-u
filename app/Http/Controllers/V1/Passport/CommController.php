<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\CommSendEmailVerify;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\Auth\RegisterService;
use App\Services\Auth\MailSendBudget;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CommController extends Controller
{

    public function sendEmailVerify(CommSendEmailVerify $request)
    {
        $inputEmail = $request->input('email');
        $email = User::normalizeEmail($inputEmail);

        $registered = User::byEmail($email)->exists();
        $purpose = $request->input('purpose') ?? ($registered ? 'reset' : 'register');

        $captchaScope = $purpose === 'reset' ? 'password_recovery' : 'user_register';
        [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $captchaScope);
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        // Registration and password reset have opposite account existence requirements.
        if ($purpose === 'register' && $registered) {
            return $this->fail([400, __('Email already exists')]);
        }
        if ($purpose === 'reset' && !$registered) {
            return $this->fail([400, __('This email is not registered in the system')]);
        }

        if ($purpose === 'register') {
            [$eligible, $error] = app(RegisterService::class)->checkRegistrationEligibility($request);
            if (!$eligible) {
                return $this->fail($error);
            }
        }

        if (!Cache::add(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email), time(), 60)) {
            return $this->fail([400, __('Email verification code has been sent, please request again later')]);
        }
        if (!MailSendBudget::reserve($email, $request->ip())) {
            Cache::forget(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email));
            return $this->fail([429, __('Sending frequently, please try again later')]);
        }
        $code = random_int(100000, 999999);
        $subject = admin_setting('app_name', 'XBoard') . __('Email verification code');

        $challengeId = bin2hex(random_bytes(16));
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), [
            'code' => $code, 'purpose' => $purpose, 'id' => $challengeId,
        ], 300);

        SendEmailJob::dispatch([
            'email' => $email,
            'subject' => $subject,
            'template_name' => 'verify',
            'challenge' => ['type' => 'verify', 'id' => $challengeId, 'purpose' => $purpose],
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'code' => $code,
                'url' => admin_setting('app_url')
            ]
        ]);

        return $this->success(true);
    }

    public function pv(Request $request)
    {
        $inviteCode = InviteCode::where('code', $request->input('invite_code'))->first();
        if ($inviteCode) {
            $inviteCode->pv = $inviteCode->pv + 1;
            $inviteCode->save();
        }

        return $this->success(true);
    }

}
