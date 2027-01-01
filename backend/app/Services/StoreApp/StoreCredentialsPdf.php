<?php

namespace App\Services\StoreApp;

use App\Models\AppVersion;
use App\Models\Branch;
use App\Models\StoreAccount;
use App\Support\Phone\PhoneNumber;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use TCPDF;

/**
 * WAFFRLI (2026-12-26, phase 6; new layout 2027-01-05) — the one-page
 * credentials sheet handed to a store (Arabic right to left, or English).
 *
 * The document only ever exists in memory: it is rendered inside the
 * transaction that creates the account or resets its password, streamed once
 * to the administrator who did it, and never written to a disk, cache, log
 * or queue. There is no way to render it again for an existing password.
 *
 * Direction: sentences are drawn in the page's direction; user names,
 * passwords, phones, e-mails and links are each drawn alone in a
 * left-to-right cell with the page's direction switched off. Nothing is
 * reversed and no direction mark is added, so the text selected in a PDF
 * reader is exactly the value.
 *
 * Positions are measured from the reading start of the page (right in
 * Arabic, left in English), in millimetres.
 */
class StoreCredentialsPdf
{
    private const GREEN = [14, 74, 56];

    private const GOLD = [197, 161, 91];

    private const INK = [31, 41, 51];

    private const MUTED = [91, 103, 117];

    private const PAPER = [246, 248, 247];

    private const LINE = [218, 224, 221];

    private const PAGE = 210.0;

    private const MARGIN = 16.0;

    /** Clear shapes for 0 O 1 l I, and embedded in the file. */
    private const MONO = 'dejavusansmonob';

    private const BRANCHES_SHOWN = 8;

    /** Where the note at the foot of the page begins. */
    private const FOOTER = 274.0;

    private TCPDF $pdf;

    private bool $rtl;

    /** Space added between the sections of a sheet with little on it (or taken from a full one). */
    private float $gap = 0;

    /** @param list<string> $branches */
    public function render(StoreAccount $account, string $storeName, array $branches, #[\SensitiveParameter] string $temporaryPassword, string $locale): string
    {
        $this->rtl = $locale === 'ar';
        $this->gap = 0;
        $free = self::FOOTER - 4 - $this->draw($account, $storeName, $branches, $temporaryPassword, $locale);
        // Drawn once to measure it, then with the free (or missing) space shared out: always one page.
        $this->gap = max(-2.5, min(9, $free / 5));
        $this->draw($account, $storeName, $branches, $temporaryPassword, $locale);

        return $this->pdf->Output('store-credentials.pdf', 'S');
    }

    /** @return float the y below the last section */
    private function draw(StoreAccount $account, string $storeName, array $branches, #[\SensitiveParameter] string $temporaryPassword, string $locale): float
    {
        $t = fn (string $key, array $replace = []) => __('fulfilment.pdf.'.$key, $replace, $locale);
        $this->open($t('title'));
        $width = self::PAGE - 2 * self::MARGIN;

        // Header: WAFFRLI, the title and the application's icon.
        $this->picture(resource_path('pdf/waffrli-logo.png'), self::MARGIN, 13, 25);
        $this->picture(resource_path('pdf/waffrli-app-icon.png'), self::PAGE - self::MARGIN - 18, 13, 18);
        $this->text($t('app_name'), self::PAGE - self::MARGIN - 32, 32, 32, 8, self::MUTED, false, 'E');
        $this->text('WAFFRLI | وفرلي', self::MARGIN + 30, 14.5, 105, 10.5, self::GOLD, true);
        $this->text($t('title'), self::MARGIN + 30, 20.5, 112, 16.5, self::GREEN, true);
        $this->icon('calendar', self::MARGIN + 30, 31.6, 4.2, self::MUTED);
        $this->text($t('issued'), self::MARGIN + 35.5, 31, 27, 8.5, self::MUTED);
        $this->value(Carbon::now(PlatformSettings::timezone())->format('Y-m-d'), self::MARGIN + 38 + $this->pdf->GetStringWidth($t('issued')), 31, 30, 8.5, self::MUTED, 'plexarabic');
        $this->rule(42);

        // Who the sheet is for.
        $y = $this->heading($t('store_section'), 47);
        $logo = $this->storeLogo($account);
        $side = $logo === null ? 0 : 30;
        if ($logo !== null) {
            $this->picture('@'.$logo, self::PAGE - self::MARGIN - 24, $y + 1, 24);
        }
        $y = $this->field('store', $t('store'), $storeName, $y, $width - $side, 13, true);
        $y = $this->field('branch', $t(count($branches) === 1 && ! $account->all_branches ? 'branch' : 'branches'), $this->branchText($account, $branches, $t), $y, $width - $side);
        $half = ($width - $side) / 2;
        $next = $this->field('holder', $t('holder'), $account->name.' · '.__('fulfilment.roles.'.$account->role, [], $locale), $y, $half);
        if (($phone = $this->contactPhone($account)) !== null) {
            $next = max($next, $this->field('phone', $t('phone'), $phone, $y, $half, offset: $half, ltr: true));
        }
        $y = max($next, $logo === null ? 0 : 47 + 8 + 28);

        // What is typed into the application.
        $y = $this->heading($t('login_section'), $y + 2 + $this->gap);
        $this->box(self::MARGIN, $y, $width, 45);
        $this->credential('user', $t('username'), (string) $account->username, $y + 3.5, $width);
        $this->rule($y + 22.5, self::MARGIN + 6, self::LINE, 0.2);
        $this->credential('password', $t('temporary_password'), $temporaryPassword, $y + 25, $width);
        $y += 50;

        $y = $this->heading($t('how_title'), $y + $this->gap);
        $links = $this->downloadLinks();
        foreach ([$t($links === [] ? 'step_install_no_link' : 'step_install'), $t('step_login'), $t('step_change', ['min' => StoreAccountService::PASSWORD_MIN]), $t('step_notifications')] as $n => $step) {
            $this->disc((string) ($n + 1), self::MARGIN + 3, $y + 3.2);
            $y = max($y + 7, $this->text($step, self::MARGIN + 9, $y, $width - 9, 10.5, self::INK)) + 1.2 + $this->gap / 4;
        }

        // The application, and help.
        if ($links !== []) {
            $y = $this->heading($t('download'), $y + 2 + $this->gap, 'app');
            $offset = self::MARGIN;
            foreach ($links as $platform => $url) {
                $this->pdf->write2DBarcode($url, 'QRCODE,M', $this->x($offset, 24), $y, 24, 24, ['border' => 0, 'padding' => 0, 'fgcolor' => self::GREEN, 'bgcolor' => false], 'N');
                $this->text($platform === 'android' ? 'Android' : 'iPhone', $offset + 27, $y + 1, 58, 10, self::INK, true);
                $this->link($url, $offset + 27, $y + 7, 58);
                $offset += 89;
            }
            $y += 27;
        }
        $support = $this->support($locale);
        if ($links !== [] && count($support) > 2) {
            // Beside the download codes there is room for the first phone and the last contact.
            $support = [$support[0], end($support)];
        }
        if ($support !== []) {
            $y = $this->heading($t('support'), $y + 2 + $this->gap, 'support');
            foreach (array_chunk($support, 2) as $row) {
                foreach ($row as $i => $contact) {
                    $this->field($contact['icon'], $contact['label'] ?? $t($contact['icon'] === 'email' ? 'email' : 'phone'), $contact['value'], $y, $width / 2, offset: $i * $width / 2, ltr: true);
                }
                $y += 12.5;
            }
        }

        $this->rule(self::FOOTER);
        $this->icon('security', self::MARGIN, self::FOOTER + 2.5, 5, self::GOLD);
        $this->text($t('security'), self::MARGIN + 7, self::FOOTER + 2, $width - 7, 8.5, self::MUTED);

        return $y;
    }

    private function open(string $title): void
    {
        // The library must throw instead of ending the process when it fails.
        defined('K_TCPDF_EXTERNAL_CONFIG') || define('K_TCPDF_EXTERNAL_CONFIG', true);
        defined('K_TCPDF_THROW_EXCEPTION_ERROR') || define('K_TCPDF_THROW_EXCEPTION_ERROR', true);

        $pdf = $this->pdf = new class('P', 'mm', 'A4', true, 'UTF-8') extends TCPDF
        {
            public function __construct(...$arguments)
            {
                parent::__construct(...$arguments);
                // No hidden "Powered by" line among the text a reader selects.
                $this->tcpdflink = false;
            }
        };
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetCreator('WAFFRLI');
        $pdf->SetAuthor('WAFFRLI');
        $pdf->SetTitle($title);
        $pdf->SetMargins(0, 0, 0);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->SetAutoPageBreak(false);
        $pdf->setFontSubsetting(true);
        foreach (['plexarabic', 'plexarabicb'] as $font) {
            $pdf->AddFont($font, '', resource_path('pdf/fonts/'.$font.'.php'));
        }
        $pdf->AddPage();
    }

    /* ------------------------------------------------------------------ drawing */

    /** The left edge of something $width wide that stands $offset from the reading start. */
    private function x(float $offset, float $width): float
    {
        return $this->rtl ? self::PAGE - $offset - $width : $offset;
    }

    /** A sentence in the page's direction. $align: S(tart) or E(nd). Returns the y below it. */
    private function text(string $text, float $offset, float $y, float $width, float $size, array $color, bool $bold = false, string $align = 'S'): float
    {
        $this->pdf->setRTL($this->rtl);
        $this->pdf->SetFont($bold ? 'plexarabicb' : 'plexarabic', '', $size);
        $this->pdf->SetTextColor(...$color);
        $start = $this->rtl ? 'R' : 'L';
        // In right-to-left mode TCPDF measures x from the right edge, like $offset.
        $this->pdf->MultiCell($width, 0, $text, 0, $align === 'S' ? $start : ($this->rtl ? 'L' : 'R'), false, 1, $offset, $y);
        $below = $this->pdf->GetY();
        $this->pdf->setRTL(false);

        return $below;
    }

    /** One left-to-right value on one line, alone in its cell, as large as fits up to $size. */
    private function value(#[\SensitiveParameter] string $value, float $offset, float $y, float $width, float $size, array $color, string $font, string $align = 'S'): void
    {
        $this->pdf->setRTL(false);
        do {
            $this->pdf->SetFont($font, '', $size);
        } while ($this->pdf->GetStringWidth($value) > $width && ($size -= 0.5) > 5);
        $this->pdf->SetTextColor(...$color);
        $this->pdf->SetXY($this->x($offset, $width), $y);
        $this->pdf->Cell($width, 0, $value, 0, 0, $this->rtl ? 'R' : 'L');
    }

    private function heading(string $text, float $y, ?string $icon = null): float
    {
        if ($icon === null) {
            $this->pdf->RoundedRect($this->x(self::MARGIN, 1.4), $y + 0.9, 1.4, 5.2, 0.7, '1111', 'F', [], self::GOLD);
        } else {
            $this->icon($icon, self::MARGIN, $y + 0.6, 6, self::GOLD);
        }
        $this->text($text, self::MARGIN + ($icon === null ? 4 : 8), $y, 150, 12, self::GREEN, true);

        return $y + 9;
    }

    /** Icon, small label and the value below it. */
    private function field(string $icon, string $label, string $value, float $y, float $width, float $size = 10.5, bool $bold = false, float $offset = 0, bool $ltr = false): float
    {
        $start = self::MARGIN + $offset;
        $this->box($start, $y + 0.6, 9, 9, 2);
        $this->icon($icon, $start + 1.8, $y + 2.4, 5.4, self::GREEN);
        $this->text($label, $start + 12, $y - 0.4, $width - 14, 8, self::MUTED);
        if ($ltr) {
            $this->value($value, $start + 12, $y + 4.2, $width - 14, $size, self::INK, 'plexarabicb');

            return $y + 12.5;
        }

        return max($y + 11.5, $this->text($value, $start + 12, $y + 3.6, $width - 14, $size, self::INK, $bold)) + 1;
    }

    private function credential(string $icon, string $label, #[\SensitiveParameter] string $value, float $y, float $width): void
    {
        $this->icon($icon, self::MARGIN + 6, $y + 0.4, 5.4, self::GOLD);
        $this->text($label, self::MARGIN + 13.5, $y, 100, 9.5, self::MUTED);
        $this->value($value, self::MARGIN + 13.5, $y + 6.5, $width - 20, 19, self::GREEN, self::MONO);
    }

    /** A Heroicons outline drawing as vector paths (resources/pdf/icons). */
    private function icon(string $name, float $offset, float $y, float $size, array $color): void
    {
        // TCPDF does not pass the drawing's own fill and stroke on to its paths.
        $svg = str_replace('<path ', sprintf('<path fill="none" stroke-width="1.5" stroke="#%02x%02x%02x" ', ...$color), (string) file_get_contents(resource_path("pdf/icons/{$name}.svg")));
        $this->pdf->ImageSVG('@'.$svg, $this->x($offset, $size), $y, $size, $size);
    }

    private function picture(string $file, float $offset, float $y, float $size): void
    {
        $x = $this->x($offset, $size);
        $this->pdf->StartTransform();
        $this->pdf->RoundedRect($x, $y, $size, $size, $size * 0.18, '1111', 'CNZ');
        $this->pdf->Image($file, $x, $y, $size, $size, 'PNG');
        $this->pdf->StopTransform();
    }

    private function box(float $offset, float $y, float $width, float $height, float $radius = 3): void
    {
        $this->pdf->RoundedRect($this->x($offset, $width), $y, $width, $height, $radius, '1111', 'DF', ['width' => 0.25, 'color' => self::LINE], self::PAPER);
    }

    private function rule(float $y, float $inset = self::MARGIN, array $color = self::GOLD, float $weight = 0.5): void
    {
        $this->pdf->Line($inset, $y, self::PAGE - $inset, $y, ['width' => $weight, 'color' => $color]);
    }

    private function disc(string $number, float $offset, float $y): void
    {
        $x = $this->x($offset, 0);
        $this->pdf->Circle($x, $y, 2.9, 0, 360, 'F', [], self::GREEN);
        $this->pdf->SetFont('plexarabicb', '', 8.5);
        $this->pdf->SetTextColor(255, 255, 255);
        $this->pdf->SetXY($x - 3, $y - 2.9);
        $this->pdf->Cell(6, 5.8, $number, 0, 0, 'C', false, '', 0, false, 'T', 'M');
    }

    private function link(string $url, float $offset, float $y, float $width): void
    {
        $this->pdf->SetFont('plexarabic', '', 7);
        $this->pdf->SetTextColor(...self::MUTED);
        $this->pdf->MultiCell($width, 0, $url, 0, $this->rtl ? 'R' : 'L', false, 1, $this->x($offset, $width), $y, true, 0, false, true, 16, 'T', true);
    }

    /* ------------------------------------------------------------------ content */

    /** @param list<string> $branches */
    private function branchText(StoreAccount $account, array $branches, \Closure $t): string
    {
        $names = implode($this->rtl ? '، ' : ', ', array_slice($branches, 0, self::BRANCHES_SHOWN));
        if (count($branches) > self::BRANCHES_SHOWN) {
            $names .= ' '.$t('more_branches', ['count' => count($branches) - self::BRANCHES_SHOWN]);
        }
        if (! $account->all_branches) {
            return $names;
        }

        return $t('all_branches').($names === '' ? '' : ' ('.$names.')');
    }

    /** The number the store gave us: its own contact number, or that of the account's only branch. */
    private function contactPhone(StoreAccount $account): ?string
    {
        $phone = $account->store?->contact_phone;
        if (blank($phone)) {
            $branches = Branch::query()->where('store_id', $account->store_id)
                ->unless($account->all_branches, fn ($q) => $q->whereIn('id', $account->branches()->select('branches.id')))->limit(2)->pluck('phone');
            $phone = $branches->count() === 1 ? $branches->first() : null;
        }

        return self::displayPhone($phone);
    }

    /**
     * "+963 944 123 456" for any stored form of a Syrian mobile; another
     * international number in one piece. A number the project's rules cannot
     * read is shown as it was stored.
     */
    public static function displayPhone(?string $stored): ?string
    {
        if (blank($stored)) {
            return null;
        }
        $phone = PhoneNumber::normalize($stored) ?? preg_replace('/[^\d+*#() \-]/u', '', $stored);

        return preg_match('/^\+963(\d{3})(\d{3})(\d{3})$/', (string) $phone, $m) ? "+963 {$m[1]} {$m[2]} {$m[3]}" : (filled($phone) ? trim((string) $phone) : null);
    }

    /** The store's logo as PNG on white (TCPDF reads no WebP), or null without a readable picture. */
    private function storeLogo(StoreAccount $account): ?string
    {
        $path = $account->store?->logo_thumb ?: $account->store?->logo;
        $bytes = filled($path) ? rescue(fn () => Storage::disk('public')->get($path), null, false) : null;
        $source = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
        if ($source === false) {
            return null;
        }
        [$w, $h] = [imagesx($source), imagesy($source)];
        $side = 400;
        $scale = min($side / $w, $side / $h);
        $canvas = imagecreatetruecolor($side, $side);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, (int) (($side - $w * $scale) / 2), (int) (($side - $h * $scale) / 2), 0, 0, (int) ($w * $scale), (int) ($h * $scale), $w, $h);
        ob_start();
        imagepng($canvas);

        return (string) ob_get_clean();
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

    /** The contacts configured in the settings, at most four. @return list<array{icon: string, label: ?string, value: string}> */
    private function support(string $locale): array
    {
        $contacts = [];
        foreach (PlatformSettings::supportPhones($locale) as $phone) {
            $contacts[$phone['phone']] = ['icon' => 'phone', 'label' => trim(($phone['label'] ?? '').($phone['is_whatsapp'] ? ' WhatsApp' : '')) ?: null, 'value' => (string) self::displayPhone($phone['phone'])];
        }
        if ($contacts === []) {
            foreach (['support.phone' => null, 'support.whatsapp' => 'WhatsApp'] as $key => $label) {
                if (filled($phone = PlatformSettings::get($key))) {
                    $contacts[$phone] ??= ['icon' => 'phone', 'label' => $label, 'value' => (string) self::displayPhone($phone)];
                }
            }
        }
        $contacts = array_slice(array_values($contacts), 0, 3);
        if (filled($email = PlatformSettings::get('support.email'))) {
            $contacts[] = ['icon' => 'email', 'label' => null, 'value' => (string) $email];
        }

        return $contacts;
    }
}
