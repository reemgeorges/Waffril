<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Http\Requests\Model\Driver\DriverChangePasswordRequest;
use App\Http\Requests\Model\Driver\DriverLoginRequest;
use App\Http\Requests\Model\Driver\DriverProfileUpdateRequest;
use App\Http\Requests\Model\Driver\DriverSessionBindRequest;
use App\Http\Requests\Model\Driver\DriverTakeoverRequest;
use App\Http\Resources\Model\Driver\DriverProfileResource;
use App\Http\Traits\GeneralTrait;
use App\Services\Driver\DriverAccountService;
use App\Services\Driver\DriverSessionService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Http\Request;

/**
 * WAFFRLI driver API (2026-11-02) — login (phone + password), logout,
 * profile and password. Drivers are created by admins; no registration.
 */
class DriverAuthController extends Controller
{
    use GeneralTrait;

    public function __construct(protected DriverAccountService $accounts, protected DriverSessionService $sessions) {}

    /** Public (before login, and for disabled accounts): the support contacts the administrators publish. */
    public function support()
    {
        try {
            return $this->apiResponse(PlatformSettings::supportContacts());
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function login(DriverLoginRequest $request)
    {
        try {
            return $this->signedIn($this->accounts->login($request->input('phone'), $request->input('password'), $request->input('device_name'), $request->input('installation_id')));
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /** 2026-12-29: the driver confirmed "sign out the other device and continue" (public: the takeover token is the proof). */
    public function takeOver(DriverTakeoverRequest $request)
    {
        try {
            return $this->signedIn($this->sessions->takeOver($request->input('takeover_token'), $request->input('installation_id'), $request->input('device_name')));
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /** 2026-12-29: an updated app links the session it already had to this installation. */
    public function bindSession(DriverSessionBindRequest $request)
    {
        try {
            return $this->apiResponse(['session' => $this->sessions->bind($request->user('driver'), $request->input('installation_id'), $request->input('device_name'))]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    private function signedIn(array $result)
    {
        return $this->apiResponse([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'driver' => DriverProfileResource::make($result['driver']),
            'session' => $result['session'],
        ]);
    }

    public function logout(Request $request)
    {
        try {
            $this->accounts->logout($request->user('driver'), is_string($request->input('device_id')) ? mb_substr($request->input('device_id'), 0, 191) : null);

            return $this->apiResponse(['message' => __('messages.driver.logged_out')]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function me(Request $request)
    {
        try {
            return $this->apiResponse(['driver' => DriverProfileResource::make($request->user('driver')->loadMissing('city')), 'session' => $this->sessions->describeCurrent($request->user('driver'))]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function updateProfile(DriverProfileUpdateRequest $request)
    {
        try {
            $driver = $this->accounts->updateProfile($request->user('driver'), $request->validated());

            return $this->apiResponse(['message' => __('messages.driver.profile_updated'), 'driver' => DriverProfileResource::make($driver)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function changePassword(DriverChangePasswordRequest $request)
    {
        try {
            $this->accounts->changePassword($request->user('driver'), $request->input('current_password'), $request->input('password'));

            return $this->apiResponse(['message' => __('messages.driver.password_changed')]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
