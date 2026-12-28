<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Pdf\TrueTypeFont;

/**
 * Une police CFF s'embarque entière. Tirée d'une collection, « entière »
 * veut dire la face choisie : un conteneur ttcf n'est pas un programme de
 * police, et rien dans le PDF ne dirait laquelle prendre.
 */
class TrueTypeCollectionFaceTest extends TestCase
{
    public function test_a_face_is_extracted_as_a_standalone_font(): void
    {
        $regular = TrueTypeFixtures::cffTables([0x41], str_repeat('REGULAR ', 40), 'Face-Regular');
        $bold = TrueTypeFixtures::cffTables([0x41, 0x42], str_repeat('BOLD ', 33), 'Face-Bold');
        $collection = TrueTypeFixtures::collection([
            TrueTypeFixtures::file($regular),
            TrueTypeFixtures::file($bold),
        ]);

        $face = new TrueTypeFont($collection, 'collection.otc', 1);
        $data = $face->getStandaloneData();

        $this->assertSame($collection, $face->getData());
        $this->assertStringStartsWith('OTTO', $data);
        $this->assertStringNotContainsString('REGULAR', $data);
        $this->assertSame(strlen(TrueTypeFixtures::file($bold)), strlen($data));

        $extracted = new TrueTypeFont($data);
        $this->assertSame('Face-Bold', $extracted->getPostScriptName());
        $this->assertSame(2, $extracted->glyphForCodepoint(0x42));

        foreach ($bold as $tag => $content) {
            $this->assertSame($content, $extracted->getTable($tag), "table {$tag}");
        }
    }

    public function test_the_table_directory_is_sorted_aligned_and_checksummed(): void
    {
        $tables = TrueTypeFixtures::cffTables([0x41], "\xFF\xFF\xFF\xFF\xFF\xFF\xFFCFF");
        $file = TrueTypeFixtures::file($tables);
        $data = (new TrueTypeFont(TrueTypeFixtures::collection([$file, $file])))->getStandaloneData();

        $tags = [];

        for ($entry = 12; $entry < 12 + count($tables) * 16; $entry += 16) {
            $tags[] = $tag = substr($data, $entry, 4);
            $offset = TrueTypeFixtures::uint32($data, $entry + 8);

            $this->assertSame(0, $offset % 4);
            $this->assertSame($tables[$tag], substr($data, $offset, strlen($tables[$tag])));

            // La somme de head se calcule checkSumAdjustment à zéro.
            $content = $tag === 'head' ? substr_replace($tables[$tag], "\0\0\0\0", 8, 4) : $tables[$tag];
            $this->assertSame(self::checksum($content), TrueTypeFixtures::uint32($data, $entry + 4), $tag);
        }

        $sorted = $tags;
        sort($sorted);
        $this->assertSame($sorted, $tags);

        // searchRange, entrySelector, rangeShift pour 7 tables.
        $this->assertSame(pack('n4', 7, 64, 2, 48), substr($data, 4, 8));
    }

    public function test_a_plain_font_file_is_returned_as_is(): void
    {
        $file = TrueTypeFixtures::file(TrueTypeFixtures::cffTables([0x41], 'CFF'));

        $this->assertSame($file, (new TrueTypeFont($file))->getStandaloneData());
    }

    public function test_a_truetype_face_keeps_its_signature(): void
    {
        $file = TrueTypeFixtures::file(TrueTypeFixtures::tables([0x41]));
        $data = (new TrueTypeFont(TrueTypeFixtures::collection([$file]), 'collection.ttc'))->getStandaloneData();

        $this->assertSame(pack('N', 0x00010000), substr($data, 0, 4));
        $this->assertSame(1, (new TrueTypeFont($data))->glyphForCodepoint(0x41));
    }

    /**
     * Le répertoire peut désigner des milliers de fois les mêmes octets :
     * recopiée table par table, une collection de 32 Ko donnerait une
     * police de 64 Mo.
     */
    #[DataProvider('repeatedRanges')]
    public function test_a_face_heavier_than_its_collection_is_rejected(bool $overlapping): void
    {
        $tables = TrueTypeFixtures::cffTables([0x41], 'CFF');
        $tables['AAAA'] = str_repeat('A', 20_000);

        for ($i = 0; $i < 100; $i++) {
            $tables[sprintf('Z%03d', $i)] = '';
        }

        $collection = TrueTypeFixtures::collection([TrueTypeFixtures::file($tables)]);
        $directory = 16 + 12;
        $shared = TrueTypeFixtures::uint32($collection, $directory + 8);
        $this->assertSame('AAAA', substr($collection, $directory, 4));

        for ($i = 0; $i < count($tables); $i++) {
            $entry = $directory + $i * 16;

            if ($collection[$entry] === 'Z') {
                $range = $overlapping ? [0, strlen($collection)] : [$shared, 20_000];
                $collection = substr_replace($collection, pack('N2', ...$range), $entry + 8, 8);
            }
        }

        $font = new TrueTypeFont($collection, 'collection.otc');

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('Collection TrueType corrompue');
        $font->getStandaloneData();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function repeatedRanges(): iterable
    {
        yield 'tables qui recouvrent tout le fichier' => [true];
        yield 'une même table sous cent étiquettes' => [false];
    }

    /**
     * Deux étiquettes pour un même contenu restent permises tant que la
     * face tient dans la collection.
     */
    public function test_a_table_shared_by_two_tags_is_kept_under_both(): void
    {
        $tables = TrueTypeFixtures::cffTables([0x41], 'CFF');
        $tables['EBLC'] = 'bitmaps ';
        $tables['bloc'] = '';
        $file = TrueTypeFixtures::file($tables);
        $collection = TrueTypeFixtures::collection([$file, $file]);

        $eblc = (int) strpos($collection, 'EBLC');
        $bloc = (int) strpos($collection, 'bloc');
        $collection = substr_replace($collection, substr($collection, $eblc + 8, 8), $bloc + 8, 8);

        $extracted = new TrueTypeFont((new TrueTypeFont($collection))->getStandaloneData());

        $this->assertSame('bitmaps ', $extracted->getTable('EBLC'));
        $this->assertSame('bitmaps ', $extracted->getTable('bloc'));
    }

    private static function checksum(string $content): int
    {
        $sum = 0;

        foreach (str_split($content, 4) as $word) {
            $sum = ($sum + TrueTypeFixtures::uint32(str_pad($word, 4, "\0"), 0)) & 0xFFFFFFFF;
        }

        return $sum;
    }
}
