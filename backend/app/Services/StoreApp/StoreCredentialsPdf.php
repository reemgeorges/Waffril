<?php

namespace App\Services\StoreApp;

use App\Models\AppVersion;
use App\Models\StoreAccount;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use TCPDF;

/**
 * WAFFRLI (2026-12-26, phase 6) — the one-page credentials sheet handed to a
 * store (Arabic right to left, or English).
 *
 * The document only ever exists in memory: it is rendered inside the
 * transaction that creates the account or resets its password, streamed once
 * to the administrator who did it, and never written to a disk, cache, log
 * or queue. There is no way to render it again for an existing password.
 */
class StoreCredentialsPdf
{
    private const GREEN = [14, 74, 56];

    private const GOLD = [197, 161, 91];

    private const INK = [31, 41, 51];

    private const MUTED = [91, 103, 117];

    private const PAPER = [246, 247, 249];

    /** @param list<string> $branches */
    public function render(StoreAccount $account, string $storeName, array $branches, string $temporaryPassword, string $locale): string
    {
        // The library must throw instead of ending the process when it fails.
        defined('K_TCPDF_EXTERNAL_CONFIG') || define('K_TCPDF_EXTERNAL_CONFIG', true);
        defined('K_TCPDF_THROW_EXCEPTION_ERROR') || define('K_TCPDF_THROW_EXCEPTION_ERROR', true);

        $rtl = $locale === 'ar';
        $t = fn (string $key, array $replace = []) => __('fulfilment.pdf.'.$key, $replace, $locale);

        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetCreator('WAFFRLI');
        $pdf->SetAuthor('WAFFRLI');
        $pdf->SetTitle($t('title'));
        $pdf->SetMargins(18, 16, 18);
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->setFontSubsetting(true);
        $fonts = resource_path('pdf/fonts/');
        $pdf->AddFont('plexarabic', '', $fonts.'plexarabic.php');
        $pdf->AddFont('plexarabicb', '', $fonts.'plexarabicb.php');
        $pdf->AddPage();
        $pdf->setRTL($rtl);

        $width = $pdf->getPageWidth() - 36;
        $color = fn (array $rgb) => $pdf->SetTextColor(...$rgb);
        // Absolute x of a box of $w mm, $offset mm from the reading start of the content area.
        $line = function (string $text, float $size, bool $bold, array $rgb, ?string $align = null, float $height = 0) use ($pdf, $color, $rtl) {
            $pdf->SetFont($bold ? 'plexarabicb' : 'plexarabic', '', $size);
            $color($rgb);
            $pdf->MultiCell(0, $height, $text, 0, $align ?? ($rtl ? 'R' : 'L'), false, 1);
        };

        // Brand header.
        $top = $pdf->GetY();
        // Images use absolute left-to-right coordinates: the logo stands at the reading start.
        $pdf->setRTL(false);
        $pdf->Image(resource_path('pdf/waffrli-logo.png'), $rtl ? $pdf->getPageWidth() - 45 : 18, $top, 27, 27, 'PNG');
        $pdf->setRTL($rtl);
        $pdf->SetXY(50, $top + 4);
        $line('WAFFRLI | وفرلي', 11, true, self::GOLD);
        $pdf->SetX(50);
        $line($t('title'), 17, true, self::GREEN);
        $pdf->SetX(50);
        $line($t('issued', ['at' => Carbon::now(PlatformSettings::timezone())->format('Y-m-d H:i')]), 9, false, self::MUTED);
        $pdf->Line(18, $top + 31, $pdf->getPageWidth() - 18, $top + 31, ['width' => 0.6, 'color' => self::GOLD]);
        $pdf->SetY($top + 36);

        $line($t('store'), 9, false, self::MUTED);
        $line($storeName, 15, true, self::INK);
        $pdf->Ln(1.5);
        $line($t('branches'), 9, false, self::MUTED);
        $line($account->all_branches ? $t('all_branches').($branches === [] ? '' : ' ('.implode($rtl ? '، ' : ', ', $branches).')') : implode($rtl ? '، ' : ', ', $branches), 11, false, self::INK);
        $pdf->Ln(1.5);
        $line($t('role'), 9, false, self::MUTED);
        $line(__('fulfilment.roles.'.$account->role, [], $locale).' · '.$account->name, 11, false, self::INK);
        $pdf->Ln(4);

        // Credentials box: values are always left to right, so they can be typed as printed.
        $box = $pdf->GetY();
        $pdf->SetFillColor(...self::PAPER);
        $pdf->SetDrawColor(218, 222, 228);
        $pdf->SetLineWidth(0.3);
        $pdf->RoundedRect(18, $box, $width, 46, 3, '1111', 'DF');
        foreach ([['username', $account->username], ['temporary_password', $temporaryPassword]] as $i => [$label, $value]) {
            $pdf->SetY($box + 4 + $i * 20.5);
            $pdf->SetX(24);
            $line($t($label), 10, false, self::MUTED);
            $pdf->setRTL(false);
            $pdf->SetX(24);
            $pdf->SetFont('courier', 'B', 19);
            $color(self::GREEN);
            $pdf->Cell($width - 12, 9, $value, 0, 1, $rtl ? 'R' : 'L');
            $pdf->setRTL($rtl);
        }
        $pdf->SetY($box + 51);

        $line($t('how_title'), 13, true, self::GREEN);
        $pdf->Ln(1);
        $link = $this->downloadLinks();
        $steps = [
            $link === [] ? $t('step_install_no_link') : $t('step_install'),
            $t('step_login'),
            $t('step_change', ['min' => StoreAccountService::PASSWORD_MIN]),
            $t('step_notifications'),
        ];
        foreach ($steps as $n => $step) {
            $line(($n + 1).'. '.$step, 11, false, self::INK);
            $pdf->Ln(0.8);
        }

        if ($link !== []) {
            $pdf->Ln(3);
            $line($t('download'), 13, true, self::GREEN);
            $y = $pdf->GetY() + 2;
            $x = 18;
            foreach ($link as $platform => $url) {
                // The code is an image: placed with absolute left-to-right coordinates.
                $pdf->setRTL(false);
                $pdf->write2DBarcode($url, 'QRCODE,M', $x, $y, 32, 32, ['border' => 0, 'padding' => 0, 'fgcolor' => self::GREEN, 'bgcolor' => false], 'N');
                $pdf->SetXY($x, $y + 33);
                $pdf->SetFont('plexarabicb', '', 9);
                $color(self::INK);
                $pdf->Cell(32, 5, $platform === 'android' ? 'Android' : 'iPhone', 0, 2, 'C');
                $pdf->SetXY($x + 35, $y + 10);
                $pdf->SetFont('plexarabic', '', 7.5);
                $color(self::MUTED);
                $pdf->MultiCell(46, 0, $url, 0, 'L', false, 1, null, null, true, 0, false, true, 22, 'T', true);
                $x += 88;
            }
            $pdf->setRTL($rtl);
            $pdf->SetY($y + 39);
        }

        $support = $this->supportLines($locale);
        if ($support !== []) {
            $pdf->Ln(3);
            $line($t('support'), 13, true, self::GREEN);
            foreach ($support as $entry) {
                $line($entry, 11, false, self::INK);
            }
        }

        $pdf->Ln(4);
        $line($t('security'), 9.5, false, self::MUTED);

        return $pdf->Output('store-credentials.pdf', 'S');
    }

    /**
     * Links an administrator configured for the store app (enabled policy,
     * https only). No link → the sheet says the administrator will send it.
     *
     * @return array<string, string> platform => url
     */
    public function downloadLinks(): array
    {
        return AppVersion::query()->where('app_type', 'store')->where('is_enabled', true)->whereNotNull('store_url')->orderBy('platform')
            ->pluck('store_url', 'platform')
            ->filter(fn ($url) => filter_var($url, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower((string) $url), 'https://'))->all();
    }

    /** @return list<string> */
    private function supportLines(string $locale): array
    {
        $lines = [];
        foreach (PlatformSettings::supportPhones($locale) as $phone) {
            // LRM keeps "+963…" readable inside a right-to-left line.
            $lines[] = trim(($phone['label'] ? $phone['label'].': ' : '')."\u{200E}".$phone['phone']."\u{200E}".($phone['is_whatsapp'] ? ' (WhatsApp)' : ''));
        }
        if ($lines === []) {
            foreach (['support.phone', 'support.whatsapp'] as $key) {
                if (filled(PlatformSettings::get($key))) {
                    $lines[] = "\u{200E}".PlatformSettings::get($key)."\u{200E}".($key === 'support.whatsapp' ? ' (WhatsApp)' : '');
                }
            }
        }
        if (filled(PlatformSettings::get('support.email'))) {
            $lines[] = (string) PlatformSettings::get('support.email');
        }

        return array_values(array_unique($lines));
    }
}
