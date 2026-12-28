<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Document\Style\PdfProtection;
use Paperdoc\Support\Pdf\PdfEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A protected PDF must be readable with its password and with nothing
 * else. Every check goes through {@see PdfEngineFixtures}: the key is
 * derived from the password and from what the FILE says, the way a
 * viewer does it — decrypting with the library's own handler would
 * succeed with any key, RC4 being its own inverse.
 */
class PdfEngineEncryptionTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_enc_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->tmpDir);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function compressionModes(): iterable
    {
        yield 'compressed' => [true];
        yield 'uncompressed' => [false];
    }

    #[DataProvider('compressionModes')]
    public function test_every_stream_and_string_decrypts_with_the_user_password(bool $compress): void
    {
        $pdf = $this->protectedDocument($compress, 'user', 'owner');

        $this->assertStringNotContainsString('TOP-SECRET', $pdf);
        $this->assertStringNotContainsString('/CIDInit', $pdf);
        $this->assertStringNotContainsString('(Adobe)', $pdf);
        $this->assertStringNotContainsString('example.org', $pdf);

        $key = PdfEngineFixtures::readerKey($pdf, 'user');
        $this->assertNotNull($key, 'the user password does not authenticate against /U');
        $this->assertNull(PdfEngineFixtures::readerKey($pdf, 'wrong'));

        $objects = PdfEngineFixtures::objects($pdf);

        // Page content.
        $page = PdfEngineFixtures::find($objects, '/\/Type \/Page\b/');
        $this->assertSame(1, preg_match('/\/Contents (\d+) 0 R/', $objects[$page], $m));
        $content = $this->decryptedStream($key, (int) $m[1], $objects);
        $this->assertStringContainsString('(TOP-SECRET page one) Tj', $content);

        // Image.
        $image = PdfEngineFixtures::find($objects, '/\/Subtype \/Image/');
        $this->assertStringStartsWith("\xFF\xD8\xFF", $this->decryptedStream($key, $image, $objects));

        // Embedded font: program, ToUnicode CMap, CIDSystemInfo strings.
        $descriptor = PdfEngineFixtures::find($objects, '/\/Type \/FontDescriptor/');
        $this->assertSame(1, preg_match('/\/FontFile2 (\d+) 0 R/', $objects[$descriptor], $m));
        $this->assertStringStartsWith("\x00\x01\x00\x00", $this->decryptedStream($key, (int) $m[1], $objects));

        $type0 = PdfEngineFixtures::find($objects, '/\/Subtype \/Type0/');
        $this->assertSame(1, preg_match('/\/ToUnicode (\d+) 0 R/', $objects[$type0], $m));
        $this->assertStringStartsWith('/CIDInit', $this->decryptedStream($key, (int) $m[1], $objects));

        $cidFont = PdfEngineFixtures::find($objects, '/\/Subtype \/CIDFontType2/');
        $this->assertSame('Adobe', PdfEngineFixtures::decryptedString($key, $cidFont, $objects[$cidFont], '/Registry'));
        $this->assertSame('Identity', PdfEngineFixtures::decryptedString($key, $cidFont, $objects[$cidFont], '/Ordering'));

        // Strings: Info, link target, bookmark.
        $this->assertSame(1, preg_match('/\/Info (\d+) 0 R/', $pdf, $m));
        $info = (int) $m[1];
        $this->assertSame('Report (Q3) C:\\temp', PdfEngineFixtures::decryptedString($key, $info, $objects[$info], '/Title'));
        $this->assertSame('Jane (QA)', PdfEngineFixtures::decryptedString($key, $info, $objects[$info], '/Author'));

        $link = PdfEngineFixtures::find($objects, '/\/Subtype \/Link/');
        $this->assertSame(
            'https://example.org/wiki/PHP_(disambiguation)',
            PdfEngineFixtures::decryptedString($key, $link, $objects[$link], '/URI'),
        );

        $bookmark = PdfEngineFixtures::find($objects, '/\/Title <[0-9a-f]+> \/Parent/');
        $this->assertSame('Chapter (one)', PdfEngineFixtures::decryptedString($key, $bookmark, $objects[$bookmark], '/Title'));
    }

    public function test_protection_set_after_the_first_pages_still_encrypts_them(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->writeText('TOP-SECRET page one', 'Helvetica', 12);
        $engine->newPage();
        $engine->writeText('TOP-SECRET page two', 'Helvetica', 12);
        $engine->setProtection(PdfProtection::make('late'));

        $pdf = $engine->output();

        $this->assertStringNotContainsString('TOP-SECRET', $pdf);

        $key = PdfEngineFixtures::readerKey($pdf, 'late');
        $this->assertNotNull($key);

        $decrypted = '';
        $objects = PdfEngineFixtures::objects($pdf);

        foreach ($objects as $number => $object) {
            if (preg_match('/\/Contents (\d+) 0 R/', $object, $m) === 1) {
                $decrypted .= $this->decryptedStream($key, (int) $m[1], $objects);
            }
        }

        $this->assertStringContainsString('(TOP-SECRET page one) Tj', $decrypted);
        $this->assertStringContainsString('(TOP-SECRET page two) Tj', $decrypted);
    }

    public function test_owner_password_alone_protects_with_an_empty_user_password(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->setProtection(PdfProtection::make('', 'owner')->disallowCopy());
        $engine->writeText('TOP-SECRET', 'Helvetica', 12);

        $pdf = $engine->output();

        $this->assertStringNotContainsString('TOP-SECRET', $pdf);

        $key = PdfEngineFixtures::readerKey($pdf, '');
        $this->assertNotNull($key);

        $objects = PdfEngineFixtures::objects($pdf);
        $page = $objects[PdfEngineFixtures::find($objects, '/\/Type \/Page\b/')];
        $this->assertSame(1, preg_match('/\/Contents (\d+) 0 R/', $page, $m));
        $this->assertStringContainsString('(TOP-SECRET) Tj', $this->decryptedStream($key, (int) $m[1], $objects));
    }

    /**
     * The RC4 handlers call for PDFDocEncoding passwords (MuPDF), but
     * poppler and Ghostscript hash the UTF-8 bytes: a file protected by
     * one password must open with it in both.
     */
    public function test_a_non_ascii_password_opens_whatever_encoding_the_reader_uses(): void
    {
        $engine = new PdfEngine();
        $engine->setProtection(PdfProtection::make('prix€5é'));
        $engine->writeText('TOP-SECRET', 'Helvetica', 12);

        $pdf = $engine->output();

        $this->assertNotNull(PdfEngineFixtures::readerKey($pdf, 'prix€5é'));
        $this->assertNotNull(PdfEngineFixtures::readerKeyAsOwner($pdf, "prix\xA05\xE9"));
        $this->assertNull(PdfEngineFixtures::readerKeyAsOwner($pdf, 'other'));
    }

    public function test_owner_and_user_passwords_stay_distinct(): void
    {
        $engine = new PdfEngine();
        $engine->setProtection(PdfProtection::make('user', 'owner'));
        $engine->writeText('TOP-SECRET', 'Helvetica', 12);

        $pdf = $engine->output();

        $this->assertNotNull(PdfEngineFixtures::readerKey($pdf, 'user'));
        $this->assertNotNull(PdfEngineFixtures::readerKeyAsOwner($pdf, 'owner'));
        $this->assertNull(PdfEngineFixtures::readerKey($pdf, 'owner'));
        $this->assertNull(PdfEngineFixtures::readerKeyAsOwner($pdf, 'user'));
    }

    public function test_output_can_be_called_twice(): void
    {
        $font = $this->tmpDir . '/twice.ttf';
        file_put_contents($font, PdfEngineFixtures::fontFor('Secret embedded'));

        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->registerTrueTypeFont('Synth', $font);
        $engine->setProtection(PdfProtection::make('user'));
        $engine->writeText('Secret embedded', 'Synth', 12);

        foreach ([$engine->output(), $engine->output()] as $pdf) {
            $key = PdfEngineFixtures::readerKey($pdf, 'user');
            $this->assertNotNull($key);

            $objects = PdfEngineFixtures::objects($pdf);
            $page = PdfEngineFixtures::find($objects, '/\/Type \/Page\b/');
            $this->assertSame(1, preg_match('/\/Contents (\d+) 0 R/', $objects[$page], $m));
            $this->assertStringContainsString(' Tj', $this->decryptedStream($key, (int) $m[1], $objects));

            $cidFont = PdfEngineFixtures::find($objects, '/\/Subtype \/CIDFontType2/');
            $this->assertSame('Adobe', PdfEngineFixtures::decryptedString($key, $cidFont, $objects[$cidFont], '/Registry'));
        }
    }

    public function test_changing_or_removing_the_protection_between_two_outputs(): void
    {
        $font = $this->tmpDir . '/change.ttf';
        file_put_contents($font, PdfEngineFixtures::fontFor('Secret embedded'));

        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->registerTrueTypeFont('Synth', $font);
        $engine->writeText('Secret embedded', 'Synth', 12);
        $engine->writeText('TOP-SECRET', 'Helvetica', 12);

        $engine->setProtection(PdfProtection::make('first'));
        $first = $engine->output();
        $this->assertNotNull(PdfEngineFixtures::readerKey($first, 'first'));

        $engine->setProtection(PdfProtection::make('second'));
        $second = $engine->output();
        $this->assertNull(PdfEngineFixtures::readerKey($second, 'first'));
        $key = PdfEngineFixtures::readerKey($second, 'second');
        $this->assertNotNull($key);

        $objects = PdfEngineFixtures::objects($second);
        $cidFont = PdfEngineFixtures::find($objects, '/\/Subtype \/CIDFontType2/');
        $this->assertSame('Adobe', PdfEngineFixtures::decryptedString($key, $cidFont, $objects[$cidFont], '/Registry'));

        $engine->setProtection(null);
        $plain = $engine->output();
        $this->assertStringNotContainsString('/Encrypt', $plain);
        $this->assertStringContainsString('(TOP-SECRET) Tj', $plain);
        $this->assertStringContainsString('/Registry (Adobe)', $plain);
    }

    public function test_a_file_protected_after_a_plain_one_holds_nothing_in_clear(): void
    {
        $engine = new PdfEngine();
        $engine->setTitle('CLEAR-TITLE');
        $engine->addOutlineEntry(1, 'CLEAR-BOOKMARK');
        $engine->beginLink('https://clear.example/');
        $engine->writeWrappedText('a link');
        $engine->endLink();

        $plain = $engine->output();
        $this->assertStringContainsString('CLEAR-TITLE', $plain);
        $this->assertCount(count(PdfEngineFixtures::objects($plain)), PdfEngineFixtures::objects($engine->output()));

        $engine->setProtection(PdfProtection::make('user'));
        $protected = $engine->output();

        $this->assertStringNotContainsString('CLEAR-TITLE', $protected);
        $this->assertStringNotContainsString('CLEAR-BOOKMARK', $protected);
        $this->assertStringNotContainsString('clear.example', $protected);
    }

    public function test_unprotected_output_keeps_literal_strings_and_plain_streams(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->setTitle('Report (Q3) C:\\temp');
        $engine->writeText('Plain text', 'Helvetica', 12);

        $pdf = $engine->output();

        $this->assertStringNotContainsString('/Encrypt', $pdf);
        $this->assertStringContainsString('/Title (Report \\(Q3\\) C:\\\\temp)', $pdf);
        $this->assertStringContainsString('(Plain text) Tj', PdfEngineFixtures::pageContent($pdf));
    }

    /**
     * The same file in real readers, when they are installed.
     */
    public function test_protected_pdf_opens_in_qpdf_poppler_and_mupdf(): void
    {
        foreach (['qpdf', 'pdftotext', 'mutool'] as $tool) {
            if (trim((string) shell_exec('command -v ' . $tool . ' 2>/dev/null')) === '') {
                $this->markTestSkipped("{$tool} is not installed");
            }
        }

        foreach ([true, false] as $compress) {
            $path = $this->tmpDir . '/protected.pdf';
            file_put_contents($path, $this->protectedDocument($compress, 'user', 'owner'));
            $file = escapeshellarg($path);

            exec("qpdf --password=user --check {$file} 2>&1", $out, $status);
            $this->assertSame(0, $status, implode("\n", $out));

            exec("qpdf --show-encryption --password=user {$file} 2>&1", $shown, $status);
            $this->assertSame(0, $status);
            $this->assertStringContainsString('R = 2', implode("\n", $shown));

            exec("qpdf --decrypt --password=user {$file} " . escapeshellarg($this->tmpDir . '/clear.pdf') . ' 2>&1', $out, $status);
            $this->assertSame(0, $status, implode("\n", $out));

            $text = (string) shell_exec("pdftotext -upw user {$file} - 2>&1");
            $this->assertStringContainsString('TOP-SECRET page one', $text);
            $this->assertStringContainsString('Secret embedded', $text);

            $text = (string) shell_exec("mutool draw -p user -F txt {$file} 2>&1");
            $this->assertStringContainsString('TOP-SECRET page one', $text);
            $this->assertStringContainsString('Secret embedded', $text);

            exec("pdftotext {$file} - 2>&1", $denied, $status);
            $this->assertNotSame(0, $status, 'the file opens without a password');
        }
    }

    /**
     * Page text, an image, an embedded font, a link, a bookmark and
     * document information — everything a protected file may hold.
     */
    private function protectedDocument(bool $compress, string $user, string $owner): string
    {
        $font = $this->tmpDir . '/synth.ttf';
        file_put_contents($font, PdfEngineFixtures::fontFor('Secret embedded'));
        $image = $this->tmpDir . '/pixel.jpg';
        file_put_contents($image, PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB));

        $engine = new PdfEngine();
        $engine->setCompression($compress);
        $engine->setProtection(PdfProtection::make($user, $owner)->disallowCopy());
        $engine->setTitle('Report (Q3) C:\\temp');
        $engine->setAuthor('Jane (QA)');
        $engine->registerTrueTypeFont('Synth', $font);

        $engine->addOutlineEntry(1, 'Chapter (one)');
        $engine->writeWrappedText('TOP-SECRET page one', 'Helvetica', 12);
        $engine->writeWrappedText('Secret embedded', 'Synth', 12);
        $engine->beginLink('https://example.org/wiki/PHP_(disambiguation)');
        $engine->writeWrappedText('a link', 'Helvetica', 12);
        $engine->endLink();
        $engine->drawImage($image, 40, 400, 16, 16);

        return $engine->output();
    }

    /**
     * @param array<int, string> $objects
     */
    private function decryptedStream(string $key, int $number, array $objects): string
    {
        $data = PdfEngineFixtures::streamData($objects[$number]);
        $this->assertNotNull($data, "object {$number} is not a stream");

        $clear = PdfEngineFixtures::decrypt($key, $number, $data);

        if (str_contains(PdfEngineFixtures::dictionary($objects[$number]), '/FlateDecode')) {
            $clear = gzuncompress($clear);
            $this->assertNotFalse($clear, "stream {$number} does not inflate once decrypted");
        }

        return $clear;
    }
}
