<?php

namespace App\Console\Commands\Waffrli;

use App\Exceptions\Messaging\OtpDeliveryException;
use App\Models\Otp;
use App\Services\Messaging\LightOtpGateway;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-05) — operator diagnostic: the DELIVERY state of one
 * LightOTP message (POST /CheckMessageStatus). It never sends a message,
 * never shows or checks a code, and prints the phone masked. It has no HTTP
 * route: it is reachable only from a shell on the server.
 *
 *   php artisan waffrli:otp-status 1234            # otps.id
 *   php artisan waffrli:otp-status <message-id>    # LightOTP message id
 *   php artisan waffrli:otp-status 1234 --save     # also store the status on the row
 */
class OtpStatusCommand extends Command
{
    protected $signature = 'waffrli:otp-status {otp : The otps.id or the LightOTP message id} {--save : Store the returned status in otps.provider_status}';

    protected $description = 'Show the LightOTP delivery status of one OTP message (diagnostic, sends nothing)';

    public function handle(LightOtpGateway $gateway): int
    {
        $ref = trim((string) $this->argument('otp'));
        $otp = ctype_digit($ref)
            ? Otp::query()->find((int) $ref)
            : Otp::query()->where('provider_message_id', $ref)->first();
        $messageId = $otp?->provider_message_id ?? (ctype_digit($ref) ? null : $ref);

        if ($messageId === null) {
            $this->error('No LightOTP message id for this OTP (not sent through LightOTP, or the send failed before LightOTP answered).');

            return self::FAILURE;
        }

        try {
            $status = $gateway->checkMessageStatus($messageId);
        } catch (OtpDeliveryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        if ($otp) {
            $rows[] = ['OTP row', '#'.$otp->id.' ('.$otp->purpose.', created '.$otp->created_at?->toDateTimeString().')'];
            $rows[] = ['Status stored at send', (string) ($otp->provider_status ?? '-')];
        }
        foreach ($status as $field => $value) {
            $rows[] = [$field, $value ?? '-'];
        }
        $this->table(['Field', 'Value'], $rows);
        $this->line('Pending/Sent = accepted by LightOTP, not yet delivered. This shows delivery only; codes are verified by the API.');

        if ($this->option('save') && $otp && $status['messageStatus'] !== null) {
            $otp->forceFill(['provider_status' => mb_substr($status['messageStatus'], 0, 32)])->save();
            $this->info('Stored the status on OTP #'.$otp->id.'.');
        }

        return self::SUCCESS;
    }
}
