<?php

namespace App\Console\Commands\Waffrli;

use App\Services\Messaging\TextMessenger;
use Illuminate\Console\Command;
use Throwable;

/**
 * WAFFRLI (2026-12-05) — OTP delivery readiness, WITHOUT sending anything.
 *
 * Checks the configured driver (fake | twilio | lightotp) and, for LightOTP,
 * that the key is present (never printed), the base URL is https and the
 * language is supported. It makes no network request and never spends
 * provider balance. Run inside the app container after deploying:
 *
 *   docker compose -f compose.prod.yaml --env-file .env.production exec app php artisan waffrli:otp-check
 */
class OtpDeliveryCheckCommand extends Command
{
    protected $signature = 'waffrli:otp-check';

    protected $description = 'Check OTP delivery configuration (no message is sent)';

    public function handle(): int
    {
        $driver = (string) config('waffrli.messaging.driver', 'fake');
        $production = app()->environment('production');
        $problems = [];

        try {
            $gateway = TextMessenger::gatewayFor($driver);
        } catch (Throwable) {
            $this->error("Unknown WAFFRLI_SMS_DRIVER [{$driver}]. Use fake, twilio or lightotp.");

            return self::FAILURE;
        }

        $rows = [['Driver', $gateway->name()], ['Environment', app()->environment()]];

        if ($driver === 'fake' && $production) {
            $problems[] = 'The fake driver sends nothing and is refused in production: customers cannot receive codes.';
        }

        if ($driver === 'lightotp') {
            $config = (array) config('waffrli.messaging.lightotp', []);
            $key = (string) ($config['api_key'] ?? '');
            $base = (string) ($config['base_url'] ?? '');
            $language = (string) ($config['language'] ?? 'ar');
            $rows[] = ['LIGHTOTP_API_KEY', $key !== '' ? 'set ('.strlen($key).' characters, value hidden)' : 'MISSING'];
            $rows[] = ['LIGHTOTP_BASE_URL', $base];
            $errorLanguage = (string) ($config['error_language'] ?? 'en');
            $rows[] = ['LIGHTOTP_LANGUAGE (message)', $language];
            $rows[] = ['LIGHTOTP_ERROR_LANGUAGE', $errorLanguage];
            $rows[] = ['Timeouts / retries', ($config['connect_timeout'] ?? 5).'s connect, '.($config['timeout'] ?? 8).'s total, '.($config['retries'] ?? 1).' retry (same idempotency key)'];
            $rows[] = ['Provider cooldown', '30 s, 60 s, 120 s ... doubling, 6 h cap (mirrored before sending)'];
            if ($key === '') {
                $problems[] = 'LIGHTOTP_API_KEY is empty.';
            }
            if (! str_starts_with($base, 'https://')) {
                $problems[] = 'LIGHTOTP_BASE_URL must start with https://.';
            }
            if (! in_array($language, ['ar', 'en', 'auto'], true)) {
                $problems[] = 'LIGHTOTP_LANGUAGE must be ar, en or auto.';
            }
            if ($errorLanguage !== 'en') {
                $this->warn('LIGHTOTP_ERROR_LANGUAGE is not "en": error codes are matched exactly and are documented in English.');
            }
            if ((int) config('otp.code_length', 6) > 8) {
                $problems[] = 'otp.code_length must be 8 or less: LightOTP accepts codes of 1-8 letters or digits.';
            }
        }

        $rows[] = ['Default country code', '+'.config('waffrli.customer.default_country_code', '963')];
        $rows[] = ['OTP length / TTL', config('otp.code_length', 6).' digits, '.config('otp.ttl_minutes', 10).' min'];
        $rows[] = ['Resend cooldown', config('otp.resend_cooldown_seconds', 60).' s'];
        $rows[] = ['Max sends per phone', config('otp.max_sends', 5).' per '.config('otp.send_window_minutes', 60).' min'];
        $rows[] = ['Max attempts per code', (string) config('otp.max_attempts', 5)];

        $this->table(['Setting', 'Value'], $rows);
        $this->line('No message was sent and no provider balance was used.');

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }
        $this->info('OTP delivery configuration looks complete.');

        return self::SUCCESS;
    }
}
