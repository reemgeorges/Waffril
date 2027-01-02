<?php

namespace Tests\Feature\StoreApp;

use App\Models\AppVersion;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Services\StoreApp\StoreCredentialsPdf;
use App\Support\Settings\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WaffrliFixtures;
use Tests\TestCase;

/**
 * 2027-01-05 — the credentials sheet: what a reader selects and copies is
 * exactly the user name, password and phone; Arabic reads right to left.
 * 2027-01-06: only the store's large logo on the left, a small WAFFRLI mark,
 * the store, its branch and the three values. Synthetic credentials only.
 */
class StoreCredentialsPdfTest extends TestCase
{
    use RefreshDatabase, WaffrliFixtures;

    private Store $shop;

    private Branch $place;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->usd();
        $this->shop = $this->store();
        $this->shop->forceFill(['name' => ['ar' => 'مطعم الشام', 'en' => 'Sham Grill'], 'contact_phone' => '+963944123456'])->save();
        $this->place = $this->branch($this->shop, $this->city());
    }

    private function sheet(string $username, string $password, string $locale = 'ar', bool $all = true): string
    {
        $account = new StoreAccount;
        $account->forceFill(['store_id' => $this->shop->id, 'username' => $username, 'name' => $locale === 'ar' ? 'نور الأحمد' : 'Nour Ahmad', 'role' => 'manager', 'language' => $locale,
            'password' => $password, 'must_change_password' => true, 'all_branches' => $all, 'is_active' => true])->save();

        return app(StoreCredentialsPdf::class)->render($account, $this->shop->getTranslation('name', $locale), [$locale === 'ar' ? 'فرع الحميدية' : 'Hamidieh'], $password, $locale);
    }

    /** Decompressed page content and the strings it draws, one entry per text operation, in order. @return array{0: string, 1: list<string>} */
    private function drawn(string $pdf): array
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $content = collect($streams[1])->map(fn ($s) => (string) @gzuncompress($s))->first(fn ($s) => str_contains($s, ' Tf '));
        preg_match_all('/\[?\(((?:\\\\.|[^\\\\()])*)\)\]? ?T[jJ]/s', (string) $content, $texts);

        return [(string) $content, array_map(fn ($raw) => mb_convert_encoding(stripcslashes($raw), 'UTF-8', 'UTF-16BE'), $texts[1])];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function credentials(): array
    {
        return [
            'the example of the specification' => ['store_hama_125', 'Ab7@X92#k'],
            'digits and signs at both ends' => ['125_hama.store-9', '#9k@Ab7!X(2)%'],
            'every sign' => ['a.b-c_d', '~!@#$%^&*()_+-=[]{}|;:\'",.<>/?\\`'],
            'brackets, letters that join in some fonts' => ['office-fifi-01', '[fi]<ffl>{O0l1I}'],
            'long' => ['a-very-long-store-username-28', 'Zx9#Zx9#Zx9#Zx9#Zx9#Zx9#Zx9#'],
        ];
    }

    #[DataProvider('credentials')]
    public function test_credentials_are_text_in_their_exact_order(string $username, string $password): void
    {
        foreach (['ar', 'en'] as $locale) {
            $pdf = $this->sheet($username.($locale === 'en' ? '.e' : ''), $password, $locale);
            [, $texts] = $this->drawn($pdf);
            // Each is one uninterrupted piece of text, so selecting it selects nothing else.
            $this->assertContains($username.($locale === 'en' ? '.e' : ''), $texts);
            $this->assertContains($password, $texts);
            $this->assertContains('+963944123456', $texts);
            $this->assertDoesNotMatchRegularExpression('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', implode('', $texts), 'No invisible characters.');
            $this->assertStringNotContainsString($password, $pdf);
            $this->assertStringContainsString('/ToUnicode', $pdf);

            // What a PDF reader copies, where the tool is installed.
            if (Process::run('command -v pdftotext')->successful()) {
                $copied = Process::input($pdf)->run('pdftotext -raw -enc UTF-8 - -')->throw()->output();
                $lines = array_map('trim', explode("\n", $copied));
                $this->assertContains($password, $lines);
                $this->assertContains($username.($locale === 'en' ? '.e' : ''), $lines);
                $this->assertContains('+963944123456', $lines);
            }
        }
    }

    public function test_the_sheet_holds_the_five_facts_and_nothing_else(): void
    {
        Setting::query()->updateOrCreate(['key' => 'support.email'], ['value' => 'help@example.test']);
        AppVersion::query()->where('app_type', 'store')->update(['is_enabled' => true, 'store_url' => 'https://example.test/store']);
        PlatformSettings::forgetMemo();
        [, $texts] = $this->drawn($this->sheet('store_hama_125', 'Ab7@X92#k', 'en', false));
        $this->assertSame(['Store Application sign-in details', 'Store name', 'Sham Grill', 'Branch', 'Hamidieh',
            'Username', 'store_hama_125', 'Password', 'Ab7@X92#k', 'Phone', '+963944123456'], array_values(array_filter(array_map('trim', $texts), filled(...))));
    }

    public function test_the_arabic_sheet_is_one_shaped_page_with_vector_icons(): void
    {
        $pdf = $this->sheet('store_hama_125', 'Ab7@X92#k');
        [$content, $texts] = $this->drawn($pdf);
        $this->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $pdf));
        $this->assertStringContainsString('/MediaBox [0.000000 0.000000 595.276000 841.890000]', $pdf);
        $this->assertSame(1, preg_match_all('#/Subtype /Image#', $pdf), 'Without a store logo: the WAFFRLI mark alone.');
        $all = implode(' ', $texts);
        // Shaped (presentation forms) and in visual order: "المتجر" is drawn from its last letter.
        $this->assertMatchesRegularExpression('/[\x{FE80}-\x{FEFC}]/u', $all);
        $this->assertDoesNotMatchRegularExpression('/[\x{0627}-\x{064A}]{3}/u', $all, 'No unshaped Arabic.');
        // Curves of the icons, drawn as paths; no icon font.
        $this->assertGreaterThan(40, preg_match_all('/ c\s/', $content));
        preg_match_all('#/BaseFont /(?:[A-Z]{6}\+)?([\w-]+)#', $pdf, $fonts);
        $this->assertSame([], array_values(array_diff(array_unique($fonts[1]), ['IBMPlexSansArabic-Regular', 'IBMPlexSansArabic-SemiBold', 'DejaVuSansMono-Bold', 'Helvetica'])));
    }

    /** Where pictures stand on the page, in mm from the left. @return list<array{w: float, x: float}> */
    private function pictures(string $pdf): array
    {
        preg_match_all('/([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm \/I\d+ Do/', $this->drawn($pdf)[0], $found, PREG_SET_ORDER);

        return array_map(fn ($m) => ['w' => round($m[1] / 72 * 25.4, 1), 'x' => round($m[3] / 72 * 25.4, 1)], $found);
    }

    public function test_the_stores_own_logo_is_large_and_on_the_left_in_both_languages(): void
    {
        $picture = function (int $w, int $h): string {
            $image = imagecreatetruecolor($w, $h);
            imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
            ob_start();
            imagewebp($image);

            return (string) ob_get_clean();
        };
        Storage::disk('public')->put('stores/a.webp', $picture(600, 600));
        Storage::disk('public')->put('stores/cover.webp', $picture(1600, 900));
        $this->shop->forceFill(['logo' => 'stores/a.webp', 'logo_thumb' => null, 'image' => 'stores/cover.webp'])->saveQuietly();
        foreach (['ar', 'en'] as $i => $locale) {
            $this->assertSame([['w' => 50.0, 'x' => 16.0], ['w' => 13.0, 'x' => 181.0]], $this->pictures($this->sheet("store_hama_{$i}", 'Ab7@X92#k', $locale)), $locale);
        }
        // A wide logo keeps its proportions, and a cover alone is not used as one.
        Storage::disk('public')->put('stores/a.webp', $picture(100, 400));
        $this->assertSame(12.5, $this->pictures($this->sheet('store_hama_3', 'Ab7@X92#k'))[0]['w']);
        // A missing or broken file never stops the sheet.
        Storage::disk('public')->put('stores/a.webp', 'not a picture');
        $this->assertSame([13.0], array_column($this->pictures($this->sheet('store_hama_4', 'Ab7@X92#k')), 'w'));
        $this->shop->forceFill(['logo' => null])->saveQuietly();
        $this->assertSame([13.0], array_column($this->pictures($this->sheet('store_hama_5', 'Ab7@X92#k')), 'w'));
    }

    public function test_the_phone_is_the_stored_one_in_international_form(): void
    {
        foreach (['0944123456', '944123456', '+963944123456', '00963944123456', '963944123456', '٠٩٤٤١٢٣٤٥٦', '+963 944 123 456'] as $stored) {
            $this->assertSame('+963944123456', StoreCredentialsPdf::internationalPhone($stored), $stored);
        }
        $this->assertSame('+963112223333', StoreCredentialsPdf::internationalPhone('011 222 3333'), 'A landline.');
        $this->assertSame('+4915112345678', StoreCredentialsPdf::internationalPhone('+49 151 12345678'));
        $this->assertSame('9999', StoreCredentialsPdf::internationalPhone('9999'), 'A short number: as it was stored.');
        $this->assertNull(StoreCredentialsPdf::internationalPhone(null));

        // No store number: the only branch's; with several branches none is guessed.
        $this->shop->forceFill(['contact_phone' => null])->save();
        $this->place->forceFill(['phone' => '+963933111222'])->save();
        $this->assertContains('+963933111222', $this->drawn($this->sheet('one_branch', 'Ab7@X92#k'))[1]);
        $this->branch($this->shop, $this->place->city);
        $this->assertNotContains('+963933111222', $this->drawn($this->sheet('two_branches', 'Ab7@X92#k'))[1]);
    }
}
