<?php

namespace Tests\Feature\StoreApp;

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
 * exactly the user name, password and phone; Arabic reads right to left; one
 * A4 page with the brand, the application's icon and vector icons. Synthetic
 * credentials only.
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
        $this->shop->forceFill(['name' => ['ar' => 'مطعم الشام', 'en' => 'Sham Grill'], 'contact_phone' => '0944 123 456'])->save();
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
            'long' => ['a-very-long-store-username-of-40-letters', 'Zx9#Zx9#Zx9#Zx9#Zx9#Zx9#Zx9#'],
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
            $this->assertContains('+963 944 123 456', $texts);
            $this->assertDoesNotMatchRegularExpression('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', implode('', $texts), 'No invisible characters.');
            $this->assertStringNotContainsString($password, $pdf);
            $this->assertStringContainsString('/ToUnicode', $pdf);

            // What a PDF reader copies, where the tool is installed.
            if (Process::run('command -v pdftotext')->successful()) {
                $copied = Process::input($pdf)->run('pdftotext -raw -enc UTF-8 - -')->throw()->output();
                $lines = array_map('trim', explode("\n", $copied));
                $this->assertContains($password, $lines);
                $this->assertContains($username.($locale === 'en' ? '.e' : ''), $lines);
            }
        }
    }

    public function test_the_arabic_sheet_is_one_shaped_page_with_brand_and_vector_icons(): void
    {
        $this->support();
        $pdf = $this->sheet('store_hama_125', 'Ab7@X92#k');
        [$content, $texts] = $this->drawn($pdf);
        $this->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $pdf));
        $this->assertStringContainsString('/MediaBox [0.000000 0.000000 595.276000 841.890000]', $pdf);
        $this->assertSame(2, preg_match_all('#/Subtype /Image#', $pdf), 'The WAFFRLI logo and the application icon.');
        $all = implode(' ', $texts);
        // Shaped (presentation forms) and in visual order: "المتجر" is drawn from its last letter.
        $this->assertMatchesRegularExpression('/[\x{FE80}-\x{FEFC}]/u', $all);
        $this->assertDoesNotMatchRegularExpression('/[\x{0627}-\x{064A}]{3}/u', $all, 'No unshaped Arabic.');
        $this->assertContains('+963 999 000 111', $texts);
        $this->assertContains('help@example.test', $texts);
        // Curves of the icons, drawn as paths; no icon font.
        $this->assertGreaterThan(150, preg_match_all('/ c\s/', $content));
        preg_match_all('#/BaseFont /(?:[A-Z]{6}\+)?([\w-]+)#', $pdf, $fonts);
        $this->assertSame([], array_values(array_diff(array_unique($fonts[1]), ['IBMPlexSansArabic-Regular', 'IBMPlexSansArabic-SemiBold', 'DejaVuSansMono-Bold', 'Helvetica'])));
    }

    private function support(): void
    {
        Setting::query()->updateOrCreate(['key' => 'support.phones'], ['value' => [['phone' => '+963999000111', 'label' => ['ar' => 'الدعم', 'en' => 'Support'], 'whatsapp' => true, 'active' => true]]]);
        Setting::query()->updateOrCreate(['key' => 'support.email'], ['value' => 'help@example.test']);
        PlatformSettings::forgetMemo();
    }

    public function test_the_stores_logo_is_shown_when_there_is_one(): void
    {
        $image = imagecreatetruecolor(300, 200);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagewebp($image);
        Storage::disk('public')->put('stores/a.webp', ob_get_clean());
        $this->shop->forceFill(['logo' => 'stores/a.webp', 'logo_thumb' => null])->saveQuietly();
        $this->assertSame(3, preg_match_all('#/Subtype /Image#', $this->sheet('store_hama_125', 'Ab7@X92#k')));
        // A missing or broken file never stops the sheet.
        Storage::disk('public')->put('stores/a.webp', 'not a picture');
        $this->assertSame(2, preg_match_all('#/Subtype /Image#', $this->sheet('store_hama_126', 'Ab7@X92#k')));
    }

    public function test_the_phone_is_the_stored_one_in_international_form(): void
    {
        foreach (['0944123456', '944123456', '+963944123456', '00963944123456', '963944123456', '٠٩٤٤١٢٣٤٥٦'] as $stored) {
            $this->assertSame('+963 944 123 456', StoreCredentialsPdf::displayPhone($stored), $stored);
        }
        $this->assertSame('011 222 3333', StoreCredentialsPdf::displayPhone('011 222 3333'), 'Not a mobile: as it was stored.');
        $this->assertNull(StoreCredentialsPdf::displayPhone(null));

        // No store number: the only branch's; with several branches none is guessed.
        $this->shop->forceFill(['contact_phone' => null])->save();
        $this->place->forceFill(['phone' => '+963933111222'])->save();
        $this->assertContains('+963 933 111 222', $this->drawn($this->sheet('one_branch', 'Ab7@X92#k'))[1]);
        $this->branch($this->shop, $this->place->city);
        $this->assertNotContains('+963 933 111 222', $this->drawn($this->sheet('two_branches', 'Ab7@X92#k'))[1]);
    }
}
