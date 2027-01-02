<?php

namespace App\Services\StoreApp;

use App\Models\Branch;
use App\Models\StoreAccount;
use App\Support\Phone\PhoneNumber;
use Illuminate\Support\Facades\Storage;
use TCPDF;

/**
 * WAFFRLI (2026-12-26, phase 6; simplified 2027-01-06) — the sign-in sheet
 * handed to a store: its own logo, name and branch, then the user name, the
 * password and the phone. Nothing else.
 *
 * The document only ever exists in memory: it is rendered inside the
 * transaction that creates the account or resets its password, streamed once
 * to the administrator who did it, and never written to a disk, cache, log
 * or queue. There is no way to render it again for an existing password.
 *
 * Direction: names and labels are drawn in the page's direction; the user
 * name, password and phone are each drawn alone in a left-to-right cell with
 * the page's direction switched off. Nothing is reversed and no direction
 * mark is added, so the text selected in a PDF reader is exactly the value.
 *
 * The store's logo stands on the left in both languages and the WAFFRLI mark
 * on the right. Other positions are measured from the reading start of the
 * page (right in Arabic, left in English). Millimetres.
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

    /** The square the store's logo fits in, and the WAFFRLI mark. */
    private const STORE_LOGO = 50.0;

    private const BRAND_LOGO = 13.0;

    /** Clear shapes for 0 O 1 l I, and embedded in the file. */
    private const MONO = 'dejavusansmonob';

    private const BRANCHES_SHOWN = 8;

    private TCPDF $pdf;

    private bool $rtl;

    /** @param list<string> $branches */
    public function render(StoreAccount $account, string $storeName, array $branches, #[\SensitiveParameter] string $temporaryPassword, string $locale): string
    {
        $this->rtl = $locale === 'ar';
        $t = fn (string $key, array $replace = []) => __('fulfilment.pdf.'.$key, $replace, $locale);
        $this->open($t('title'));
        $width = self::PAGE - 2 * self::MARGIN;
        $top = self::MARGIN;

        $logo = $this->storeLogo($account);
        if ($logo !== null) {
            $this->storePicture($logo, $top);
        }
        $this->pdf->Image(resource_path('pdf/waffrli-logo.png'), self::PAGE - self::MARGIN - self::BRAND_LOGO, $top, self::BRAND_LOGO, self::BRAND_LOGO, 'PNG');

        // Beside the logo; the whole width when the store has none.
        $taken = $logo === null ? 0 : self::STORE_LOGO + 8;
        $start = self::MARGIN + ($this->rtl ? 0 : $taken);
        $this->text($t('title'), $start + ($this->rtl ? self::BRAND_LOGO + 4 : 0), $top + 3, $width - $taken - self::BRAND_LOGO - 4, 11, self::MUTED);
        $y = $this->named('store', $t('store'), $storeName, $start, $top + 17, $width - $taken, 17);
        if ($branches !== [] || $account->all_branches) {
            $y = $this->named('branch', $t(count($branches) === 1 && ! $account->all_branches ? 'branch' : 'branches'), $this->branchText($account, $branches, $t), $start, $y + 2, $width - $taken, 11.5);
        }
        $y = max($y, $logo === null ? 0 : $top + self::STORE_LOGO) + 7;

        $rows = [['user', $t('username'), (string) $account->username, 19], ['password', $t('password'), $temporaryPassword, 19]];
        if (($phone = $this->contactPhone($account)) !== null) {
            $rows[] = ['phone', $t('phone'), $phone, 15];
        }
        $this->pdf->RoundedRect(self::MARGIN, $y, $width, 21 * count($rows), 3, '1111', 'DF', ['width' => 0.25, 'color' => self::LINE], self::PAPER);
        foreach ($rows as $i => [$icon, $label, $value, $size]) {
            if ($i > 0) {
                $this->pdf->Line(self::MARGIN + 6, $y, self::PAGE - self::MARGIN - 6, $y, ['width' => 0.2, 'color' => self::LINE]);
            }
            $this->icon($icon, self::MARGIN + 6, $y + 3.2, 5.4, self::GOLD);
            $this->text($label, self::MARGIN + 13.5, $y + 2.8, 100, 9.5, self::MUTED);
            $this->value($value, self::MARGIN + 13.5, $y + 9.2, $width - 20, $size);
            $y += 21;
        }

        return $this->pdf->Output('store-credentials.pdf', 'S');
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

    /** Words in the page's direction. Returns the y below them. */
    private function text(string $text, float $offset, float $y, float $width, float $size, array $color, bool $bold = false): float
    {
        $this->pdf->setRTL($this->rtl);
        $this->pdf->SetFont($bold ? 'plexarabicb' : 'plexarabic', '', $size);
        $this->pdf->SetTextColor(...$color);
        // In right-to-left mode TCPDF measures x from the right edge, like $offset.
        $this->pdf->MultiCell($width, 0, $text, 0, $this->rtl ? 'R' : 'L', false, 1, $offset, $y);
        $below = $this->pdf->GetY();
        $this->pdf->setRTL(false);

        return $below;
    }

    /** One left-to-right value on one line, alone in its cell, as large as fits up to $size. */
    private function value(#[\SensitiveParameter] string $value, float $offset, float $y, float $width, float $size): void
    {
        $this->pdf->setRTL(false);
        do {
            $this->pdf->SetFont(self::MONO, '', $size);
        } while ($this->pdf->GetStringWidth($value) > $width && ($size -= 0.5) > 5);
        $this->pdf->SetTextColor(...self::GREEN);
        $this->pdf->SetXY($this->x($offset, $width), $y);
        $this->pdf->Cell($width, 0, $value, 0, 0, $this->rtl ? 'R' : 'L');
    }

    /** Icon, small label and the name below it. */
    private function named(string $icon, string $label, string $name, float $offset, float $y, float $width, float $size): float
    {
        $this->icon($icon, $offset, $y + 0.3, 5.4, self::GOLD);
        $this->text($label, $offset + 7.5, $y, $width - 7.5, 9, self::MUTED);

        return $this->text($name, $offset + 7.5, $y + 4.6, $width - 7.5, $size, self::INK, true);
    }

    /** A Heroicons outline drawing as vector paths (resources/pdf/icons). */
    private function icon(string $name, float $offset, float $y, float $size, array $color): void
    {
        // TCPDF does not pass the drawing's own fill and stroke on to its paths.
        $svg = str_replace('<path ', sprintf('<path fill="none" stroke-width="1.5" stroke="#%02x%02x%02x" ', ...$color), (string) file_get_contents(resource_path("pdf/icons/{$name}.svg")));
        $this->pdf->ImageSVG('@'.$svg, $this->x($offset, $size), $y, $size, $size);
    }

    /** The store's logo in its own proportions, against the left margin. @param array{0: string, 1: float} $logo PNG, width ÷ height */
    private function storePicture(array $logo, float $y): void
    {
        [$png, $ratio] = $logo;
        $w = min(self::STORE_LOGO, self::STORE_LOGO * $ratio);
        $h = $w / $ratio;
        $y += (self::STORE_LOGO - $h) / 2;
        $this->pdf->StartTransform();
        $this->pdf->RoundedRect(self::MARGIN, $y, $w, $h, min(3, $w / 8, $h / 8), '1111', 'CNZ');
        $this->pdf->Image('@'.$png, self::MARGIN, $y, $w, $h, 'PNG');
        $this->pdf->StopTransform();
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

        return self::internationalPhone($phone);
    }

    /**
     * "+963944123456" in one piece for any stored form of a Syrian number,
     * also a landline (011… → +96311…). What cannot be read as a phone number
     * is shown as it was stored.
     */
    public static function internationalPhone(?string $stored): ?string
    {
        if (blank($stored)) {
            return null;
        }
        $phone = PhoneNumber::normalize($stored) ?? preg_replace(['/[\s()\-.]/u', '/^00/', '/^0(?=\d{8,9}$)/'], ['', '+', '+963'], $stored);

        return preg_match('/^\+[1-9]\d{6,14}$/', (string) $phone) === 1 ? $phone : trim($stored);
    }

    /**
     * The store's own logo (never its cover) as PNG on white, because TCPDF
     * reads no WebP; null without a readable picture.
     *
     * @return array{0: string, 1: float}|null PNG, width ÷ height
     */
    private function storeLogo(StoreAccount $account): ?array
    {
        $path = $account->store?->logo ?: $account->store?->logo_thumb;
        $bytes = filled($path) ? rescue(fn () => Storage::disk('public')->get($path), null, false) : null;
        $source = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
        if ($source === false) {
            return null;
        }
        [$w, $h] = [imagesx($source), imagesy($source)];
        $scale = min(1, 800 / max($w, $h));
        [$toW, $toH] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $canvas = imagecreatetruecolor($toW, $toH);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $toW, $toH, $w, $h);
        ob_start();
        imagepng($canvas);

        return [(string) ob_get_clean(), $w / $h];
    }
}
