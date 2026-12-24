<?php

namespace App\Http\Controllers\Store;

use App\Http\Requests\Model\StoreApp\StoreChangePasswordRequest;
use App\Http\Requests\Model\StoreApp\StoreLoginRequest;
use App\Http\Requests\Model\StoreApp\StoreProfileUpdateRequest;
use App\Http\Resources\Model\StoreApp\StoreAccountResource;
use App\Notifications\StoreOrderUpdate;
use App\Services\StoreApp\StoreAuthService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Http\Request;

/**
 * WAFFRLI Store Application (2026-12-26, phase 6) — sign-in, profile,
 * password, sessions, notification preferences and support. Accounts are
 * created by administrators only; there is no registration route.
 */
class StoreAuthController extends StoreController
{
    public function __construct(protected StoreAuthService $auth) {}

    public function login(StoreLoginRequest $request)
    {
        return $this->respond(function () use ($request) {
            $result = $this->auth->login($request->input('username'), $request->input('password'), $request->input('device_name'), $request->input('device_id'));

            return ['token' => $result['token'], 'token_type' => 'Bearer', 'must_change_password' => (bool) $result['account']->must_change_password, 'account' => StoreAccountResource::make($result['account'])];
        });
    }

    public function logout(Request $request)
    {
        return $this->respond(function () use ($request) {
            $this->auth->logout($this->account($request));

            return ['message' => __('fulfilment.messages.logged_out')];
        });
    }

    public function me(Request $request)
    {
        return $this->respond(fn () => ['account' => StoreAccountResource::make($this->account($request))]);
    }

    public function updateProfile(StoreProfileUpdateRequest $request)
    {
        return $this->respond(function () use ($request) {
            $account = $this->account($request);
            $data = $request->validated();
            if (array_key_exists('language', $data)) {
                $account->language = $data['language'];
            }
            if (array_key_exists('muted_notifications', $data)) {
                // Essential alerts (new orders, deadlines, cancellations, driver at the store) cannot be muted.
                $account->notification_preferences = ['muted' => array_values(array_intersect(StoreOrderUpdate::OPTIONAL, (array) $data['muted_notifications']))];
            }
            $account->save();

            return ['message' => __('fulfilment.messages.profile_updated'), 'account' => StoreAccountResource::make($account)];
        });
    }

    public function changePassword(StoreChangePasswordRequest $request)
    {
        return $this->respond(function () use ($request) {
            $this->auth->changePassword($this->account($request), $request->input('current_password'), $request->input('password'));

            return ['message' => __('fulfilment.messages.password_changed'), 'account' => StoreAccountResource::make($this->account($request)->refresh())];
        });
    }

    public function sessions(Request $request)
    {
        return $this->respond(fn () => ['sessions' => $this->auth->sessions($this->account($request))]);
    }

    public function endSession(Request $request, string $session)
    {
        return $this->respond(function () use ($request, $session) {
            $this->auth->endSession($this->account($request), (int) $session);

            return ['message' => __('fulfilment.messages.session_revoked')];
        });
    }

    public function endOtherSessions(Request $request)
    {
        return $this->respond(fn () => ['revoked' => $this->auth->endOthers($this->account($request)), 'message' => __('fulfilment.messages.sessions_revoked')]);
    }

    /** Public: shown on the login screen. The contacts configured by the administrators, null when not set. */
    public function support()
    {
        return $this->respond(function () {
            $phones = PlatformSettings::supportPhones();
            $email = PlatformSettings::get('support.email');

            return [
                'support_phone' => PlatformSettings::get('support.phone') ?: ($phones[0]['phone'] ?? null),
                'support_whatsapp' => PlatformSettings::get('support.whatsapp') ?: (collect($phones)->firstWhere('is_whatsapp', true)['phone'] ?? null),
                'support_email' => filled($email) ? $email : null,
                'support_phones' => $phones,
            ];
        });
    }
}
