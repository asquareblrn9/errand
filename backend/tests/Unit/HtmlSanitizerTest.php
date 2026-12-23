<?php

namespace Tests\Unit;

use App\Support\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_plain_text_is_untouched(): void
    {
        $this->assertSame('Buy 2 loaves & milk', HtmlSanitizer::clean('  Buy 2 loaves & milk '));
    }

    public function test_editor_markup_survives(): void
    {
        $html = '<p>Get <strong>bread</strong> and <em>milk</em></p><ul><li>one</li></ul>';
        $this->assertSame($html, HtmlSanitizer::clean($html));
    }

    public function test_scripts_handlers_and_js_links_are_removed(): void
    {
        $out = HtmlSanitizer::clean(
            '<p onclick="steal()">Hi<script>alert(1)</script></p>'
            .'<img src=x onerror=alert(1)><a href="javascript:alert(1)">x</a>'
            .'<iframe src="https://evil"></iframe><style>p{}</style>'
        );

        $this->assertStringNotContainsStringIgnoringCase('script', $out);
        $this->assertStringNotContainsStringIgnoringCase('onclick', $out);
        $this->assertStringNotContainsStringIgnoringCase('onerror', $out);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $out);
        $this->assertStringNotContainsStringIgnoringCase('iframe', $out);
        $this->assertStringNotContainsString('<img', $out);
        $this->assertStringContainsString('<p>Hi</p>', $out);
    }

    public function test_safe_links_get_rel_and_unknown_tags_are_unwrapped(): void
    {
        $out = HtmlSanitizer::clean('<div><span style="color:red">Shop at <a href="https://shop.ng" class="x">shop</a></span></div>');

        $this->assertSame('Shop at <a href="https://shop.ng" rel="noopener noreferrer nofollow" target="_blank">shop</a>', $out);
    }

    public function test_utf8_and_text_length(): void
    {
        $this->assertSame('<p>Ọjà ₦500</p>', HtmlSanitizer::clean('<p>Ọjà ₦500</p>'));
        $this->assertSame(8, HtmlSanitizer::textLength('<p>Ọjà <b>₦500</b></p>'));
    }
}
