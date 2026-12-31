<?php

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * WAFFRLI (2027-01-04) — Arabic texts shown to people have no closing full
 * stop. Points between sentences, decimals, links and "ل.س" stay.
 */
class ArabicPunctuationTest extends TestCase
{
    private const CLOSING = '/[\p{Arabic}\w)»}]\.[\s"»)]*$/u';

    public function test_translations_have_no_closing_full_stop(): void
    {
        $wrong = [];
        foreach (File::allFiles(lang_path('ar')) as $file) {
            foreach (Arr::dot((array) require $file->getPathname()) as $key => $text) {
                if (is_string($text) && preg_match('/\p{Arabic}/u', $text) && preg_match(self::CLOSING, $text)) {
                    $wrong[] = $file->getFilename().': '.$key;
                }
            }
        }
        $this->assertSame([], $wrong);
        $this->assertSame('. ', __('messages.sentence_separator', [], 'ar'), 'two messages in one answer stay two sentences');
    }

    public function test_texts_written_in_the_code_have_none_either(): void
    {
        $wrong = [];
        foreach ([...File::allFiles(app_path()), ...File::allFiles(resource_path('views'))] as $file) {
            foreach (file($file->getPathname()) as $n => $line) {
                if (! preg_match('/^\s*(\*|\/\/|\/\*|\{\{--)/', $line) && preg_match('/\p{Arabic}[)»]?\.\s*([\'"<]|$)/u', preg_replace('/ل\.س\.?/u', '', $line))) {
                    $wrong[] = $file->getRelativePathname().':'.($n + 1);
                }
            }
        }
        $this->assertSame([], $wrong);
    }
}
