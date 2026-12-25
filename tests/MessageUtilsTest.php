<?php

namespace KwtSMS\Tests;

use KwtSMS\MessageUtils;
use PHPUnit\Framework\TestCase;

class MessageUtilsTest extends TestCase
{
    public function testCleanMessage(): void
    {
        // Html handling
        $this->assertSame('No HTML allowed.', MessageUtils::clean_message('<b>No HTML allowed.</b>'));

        // Numerals
        $this->assertSame('Amount: 1234', MessageUtils::clean_message('Amount: ١٢٣٤'));
        $this->assertSame('1234', MessageUtils::clean_message('۱۲۳۴'));

        // Emojis stripped
        $this->assertSame('Hello ', MessageUtils::clean_message('Hello 😀'));
        $this->assertSame('Cool test', MessageUtils::clean_message('Cool test🔥'));
        $this->assertSame('Unicode block', MessageUtils::clean_message('Unicode block👩‍🚀'));

        // Control characters stripped
        // \xE2\x80\x8B is the Zero-width space
        $this->assertSame('Clean', MessageUtils::clean_message("C\xE2\x80\x8Blean"));
        // \xC2\xAD is the soft hyphen
        $this->assertSame('Hyphenate', MessageUtils::clean_message("Hyphen\xC2\xADate"));

        // Newlines and tabs preserved, CRLF becomes a newline
        $this->assertSame("A\nB", MessageUtils::clean_message("A\nB"));
        $this->assertSame("A\tB", MessageUtils::clean_message("A\tB"));
        $this->assertSame("A\nB", MessageUtils::clean_message("A\r\nB"));

        // Arabic text itself must NOT be stripped
        $this->assertSame('مرحبا بالعالم', MessageUtils::clean_message('مرحبا بالعالم'));

        // Extended emoji ranges (added: flags, keycap, mahjong tiles, tags block)

        // Country flags: Regional Indicator Symbols (U+1F1E0-U+1F1FF, below old start of 1F300)
        // 🇺🇸 = U+1F1FA (U) + U+1F1F8 (S)
        $this->assertSame('Flag: ', MessageUtils::clean_message("Flag: \u{1F1FA}\u{1F1F8}"));

        // Mahjong tile 🀄 (U+1F004): below old start of 0x1F300
        $this->assertSame('', MessageUtils::clean_message("\u{1F004}"));

        // Keycap U+20E3: Combining Enclosing Keycap (used in 1️⃣ = "1" + U+FE0F + U+20E3)
        // Digit "1" must be preserved; only the emoji modifier characters are stripped
        $this->assertSame('1', MessageUtils::clean_message("1\u{FE0F}\u{20E3}"));

        // Tags block U+E0062: used in subdivision flag sequences (e.g. 🏴󠁧󠁢󠁳󠁣󠁴󠁿 for Scotland)
        $this->assertSame('', MessageUtils::clean_message("\u{E0062}"));
    }

    public function testCleanMessageInvalidUtf8(): void
    {
        // Lone high bytes are stripped before /u patterns run
        $this->assertSame('hello world', MessageUtils::clean_message("hello\xFF world"));
        $this->assertSame('hello world', MessageUtils::clean_message("hello\x80 world"));

        // Truncated multibyte sequence (2 of 3 bytes): invalid bytes stripped, ASCII kept
        $this->assertSame('AB', MessageUtils::clean_message("A\xE2\x80B"));

        // Overlong 2-byte sequence (0xC0, 0xC1 are never valid): stripped
        $this->assertSame('ok', MessageUtils::clean_message("o\xC0k"));

        // Valid multibyte Arabic is preserved even when surrounded by invalid bytes
        $this->assertSame('مرحبا', MessageUtils::clean_message("\xFF\xFEمرحبا\xFE\xFF"));
    }

    public function testKeepsComparisonSignsAndStripsTags(): void
    {
        foreach (['1 < 2', '1<2', 'price <5 KD', 'a < b > c', 'x <> y', '5 <6 and 7> 3'] as $text) {
            $this->assertSame($text, MessageUtils::clean_message($text));
        }
        $this->assertSame('x', MessageUtils::clean_message('<b>x</b>'));
        $this->assertSame('ab', MessageUtils::clean_message('a<br/>b<!-- c -->'));
        $this->assertSame("", MessageUtils::clean_message("<<x>a href=http://e.example>"));
        $this->assertSame("hi", MessageUtils::clean_message("<\u{200B}b>hi"));
        $this->assertSame("q", MessageUtils::clean_message("</<b>b>q"));
    }

    public function testEmojiLineEndingsAndHiddenMarks(): void
    {
        $this->assertSame('', MessageUtils::clean_message("\u{231A}\u{23F0}\u{2B50}\u{2B55}\u{2B1B}\u{25FD}"));
        $this->assertSame("a\nb\nc", MessageUtils::clean_message("a\r\nb\rc"));
        $this->assertSame('abcde', MessageUtils::clean_message("a\u{061C}b\u{180E}c\u{0085}d\u{200E}e"));
    }
}
