<?php

namespace Tests\Unit\Printing;

use App\Services\Printing\EscPosPayloadService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * ESCPOS-URDU-WRAP-1 — slip text is wrapped by LETTERS, never inside one.
 *
 * PHP's wordwrap() counts bytes and the scaled-text splitter used /\R/ without the u flag (which takes
 * the byte 0x85 as a line break). Both cut Urdu letters (two bytes each) in half, the slip stopped being
 * valid UTF-8 and MySQL refused to store it (1366 on print_jobs.raw_payload, Urdu customer name, 15 Dec).
 *
 * English text must keep the exact bytes it had: the safe wrap hands plain ASCII straight to wordwrap().
 */
class EscPosTextWrapTest extends TestCase
{
    private const NAME = '~نمرہ اصغر';

    private EscPosPayloadService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = (new ReflectionClass(EscPosPayloadService::class))->newInstanceWithoutConstructor();
    }

    public function test_english_text_wraps_exactly_as_wordwrap_did(): void
    {
        $samples = [
            'BEEF CHANGEZI PULAO (1/2 KG)',
            'Deliver to: House 12, Street 4, Block 13-B, Gulistan-e-Johar, near Masjid',
            'Supercalifragilisticexpialidocious-and-then-some-more-text',
            '  NOTE: Less spicy, no onion, extra raita on the side please',
            'two  spaces   here    and a verylongwordthatmustbecutsomewhere',
            '',
            'x',
        ];
        foreach ($samples as $text) {
            foreach ([6, 8, 13, 14, 19, 21, 40, 42] as $width) {
                $this->assertSame(wordwrap($text, $width, "\n", true), $this->wrap($text, $width), "\"$text\" at $width");
                $this->assertSame(wordwrap($text, $width, "\n      ", true), $this->wrap($text, $width, "\n      "), "\"$text\" at $width, indented break");
            }
        }
    }

    public function test_urdu_is_never_cut_inside_a_letter(): void
    {
        $long = str_repeat('م', 30);   // م = D9 85: the byte the old splitter mistook for a line break
        foreach ([self::NAME, 'کم مرچ، پیاز کے بغیر، رائتہ الگ', $long, 'NOTE: ' . $long . ' less spicy'] as $text) {
            foreach ([6, 8, 10, 19, 21, 42] as $width) {
                $out = $this->wrap($text, $width);
                $this->assertTrue(mb_check_encoding($out, 'UTF-8'), "valid UTF-8: \"$text\" at $width");
                foreach (explode("\n", $out) as $line) {
                    $this->assertLessThanOrEqual($width, mb_strlen($line), "\"$line\" fits $width letters");
                }
                // Nothing lost and nothing added: only spaces became breaks, or a long word was split.
                $this->assertSame(str_replace(' ', '', $text), str_replace(["\n", ' '], '', $out), "\"$text\" at $width");
            }
        }
    }

    public function test_urdu_breaks_at_the_same_letter_positions_english_would(): void
    {
        // Same shape, one letter per letter: the Urdu wrap must put its breaks where the English one does.
        $urdu = 'نمرہ اصغر بلاک تیرہ گلستان جوہر';
        $latin = 'abcd efgh ijkl mnop qrstuv wxyz';
        $this->assertSame(mb_strlen($urdu), strlen($latin));
        foreach ([5, 8, 10, 14, 21] as $width) {
            $positions = fn (string $s) => array_map('mb_strlen', explode("\n", $s));
            $this->assertSame($positions(wordwrap($latin, $width, "\n", true)), $positions($this->wrap($urdu, $width)), "at $width");
        }
    }

    public function test_a_scaled_urdu_customer_name_keeps_every_letter(): void
    {
        // The live case: the bill's customer line at a set size goes through scaled().
        foreach ([['w' => 1, 'h' => 2], ['w' => 2, 'h' => 2]] as $scale) {
            $out = $this->call('scaled', 'Customer: ' . self::NAME, $scale, true);
            $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
            $this->assertStringContainsString(self::NAME, str_replace("\n", ' ', $out));
        }
        // Real line breaks still split paragraphs, as before.
        $this->assertStringContainsString("ONE\nTWO\nTHREE\nFOUR\n", $this->call('scaled', "ONE\r\nTWO\nTHREE\rFOUR", ['w' => 1, 'h' => 1]));
    }

    public function test_an_urdu_instruction_under_an_item_keeps_every_letter(): void
    {
        $note = '  NOTE: ' . str_repeat('م', 25) . ' کم مرچ';
        $out = $this->call('subRow', $note, ['w' => 2, 'h' => 2], true);
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
        $printed = preg_replace('/\x1D!.|\x1BE./s', '', $out);   // size + bold bytes
        $this->assertSame(str_replace(' ', '', $note), str_replace([' ', "\n"], '', $printed));
    }

    private function wrap(string $text, int $width, string $break = "\n"): string
    {
        return $this->call('wrap', $text, $width, $break);
    }

    private function call(string $method, mixed ...$args): string
    {
        $m = (new ReflectionClass($this->svc))->getMethod($method);
        $m->setAccessible(true);

        return $m->invoke($this->svc, ...$args);
    }
}
