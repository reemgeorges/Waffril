<?php

namespace App\Http\Controllers\Customer;

use App\Http\Requests\Model\Customer\CustomerPhoneRequest;
use App\Http\Requests\Model\Customer\CustomerRegisterRequest;
use App\Http\Requests\Model\Customer\CustomerVerifyOtpRequest;
use App\Http\Resources\Model\Customer\CustomerProfileResource;
use App\Services\Customer\Auth\AssistedOtpService;
use App\Services\Customer\Auth\CustomerAuthService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Http\Request;

/** WAFFRLI customer API (2026-11-03) — phone OTP login/registration, logout, recovery. */
class CustomerAuthController extends CustomerController
{
    public function __construct(protected CustomerAuthService $auth) {}

    /**
     * Public (before login): the support contacts configured by the admins
     * (PlatformSettings support.phone / support.whatsapp, E.164) so the OTP
     * screen can offer "Contact support". Nothing is invented: null when not
     * configured. `otp_assistance_enabled` only says whether staff can issue
     * assisted codes (config); it never reveals who or how.
     */
    public function support()
    {
        $phones = PlatformSettings::supportPhones();

        return $this->respond(fn () => [
            // Legacy single fields (kept): the dedicated setting, else the first active number of the list.
            'support_phone' => $this->contact(PlatformSettings::get('support.phone')) ?? ($phones[0]['phone'] ?? null),
            'support_whatsapp' => $this->contact(PlatformSettings::get('support.whatsapp'))
                ?? (collect($phones)->firstWhere('is_whatsapp', true)['phone'] ?? null),
            'otp_assistance_enabled' => AssistedOtpService::enabled(),
            // 2026-12-17: public company information (null when not set).
            'support_email' => $this->text(PlatformSettings::get('support.email')),
            'company' => [
                'head_office_location' => $this->text(PlatformSettings::get('general.head_office_location')),
                'commercial_registration_details' => $this->text(PlatformSettings::get('general.commercial_registration_details')),
            ],
            // 2026-12-20: every active support number, in the admins' order (additive).
            'support_phones' => $phones,
        ]);
    }

    protected function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    protected function contact(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\+[1-9]\d{6,14}$/', $value) ? $value : null;
    }

    public function requestOtp(CustomerPhoneRequest $request)
    {
        return $this->respond(fn () => ['message' => __('messages.customer.otp_sent')] + $this->auth->requestOtp($request->input('phone'), $request->ip()));
    }

    public function verifyOtp(CustomerVerifyOtpRequest $request)
    {
        return $this->respond(function () use ($request) {
            $result = $this->auth->verifyOtp($request->input('phone'), $request->input('code'), $request->only(['device_name', 'device_id']), $request->ip());
            if ($result['status'] === 'logged_in') {
                $result['token_type'] = 'Bearer';
                $result['user'] = CustomerProfileResource::make($result['user']);
            }

            return $result;
        });
    }

    public function register(CustomerRegisterRequest $request)
    {
        return $this->respond(function () use ($request) {
            $result = $this->auth->register($request->input('registration_token'), $request->only(['first_name', 'last_name', 'language']), $request->only(['device_name', 'device_id']));

            return ['status' => 'registered', 'token' => $result['token'], 'token_type' => 'Bearer', 'user' => CustomerProfileResource::make($result['user'])];
        });
    }

    public function logout(Request $request)
    {
        return $this->respond(function () use ($request) {
            $this->auth->logout($this->customer($request), $request->input('device_id'));

            return ['message' => __('messages.customer.logged_out')];
        });
    }

    public function requestRecovery(CustomerPhoneRequest $request)
    {
        return $this->respond(fn () => ['message' => __('messages.customer.otp_sent')] + $this->auth->requestRecoveryOtp($request->input('phone'), $request->ip()));
    }

    public function recover(CustomerVerifyOtpRequest $request)
    {
        return $this->respond(function () use ($request) {
            $result = $this->auth->recover($request->input('phone'), $request->input('code'), $request->only(['device_name', 'device_id']), $request->ip());

            return ['message' => __('messages.customer.recovered'), 'token' => $result['token'], 'token_type' => 'Bearer', 'user' => CustomerProfileResource::make($result['user'])];
        });
    }
}
