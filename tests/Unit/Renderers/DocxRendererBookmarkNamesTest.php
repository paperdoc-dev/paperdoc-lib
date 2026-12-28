<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Bookmark, Document, Heading, Paragraph, Section, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Renderers\DocxRenderer;

/**
 * A Word bookmark name is at most 40 letters, digits and underscores:
 * distinct ids must still get distinct names, and a link must carry the
 * name of the bookmark it targets.
 */
class DocxRendererBookmarkNamesTest extends TestCase
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @return array{bookmarks: array<string, string>, anchors: array<string, string>}
     *         heading / paragraph text => bookmark name, link text => anchor
     */
    private function names(Section $section): array
    {
        $doc = Document::make('docx', 'Bookmarks');
        $doc->addSection($section);

        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_bm_');

        try {
            file_put_contents($tmp, (new DocxRenderer())->render($doc));

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();
        } finally {
            @unlink($tmp);
        }

        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS_W);

        $bookmarks = [];
        $starts = $xpath->query('//w:bookmarkStart');
        $this->assertNotFalse($starts);
        foreach ($starts as $start) {
            $this->assertInstanceOf(\DOMElement::class, $start);
            $bookmarks[(string) $start->parentNode?->textContent] = $start->getAttributeNS(self::NS_W, 'name');
        }

        $anchors = [];
        $links = $xpath->query('//w:hyperlink[@w:anchor]');
        $this->assertNotFalse($links);
        foreach ($links as $link) {
            $this->assertInstanceOf(\DOMElement::class, $link);
            $anchors[(string) $link->textContent] = $link->getAttributeNS(self::NS_W, 'anchor');
        }

        return ['bookmarks' => $bookmarks, 'anchors' => $anchors];
    }

    private function link(string $text, string $anchor, string $url = ''): Paragraph
    {
        return (new Paragraph())->addRun(new TextRun($text, null, TextLink::make($url, $anchor)));
    }

    public function test_ascii_ids_keep_their_names(): void
    {
        $section = Section::make('main');
        $section->addElement(Heading::make('Intro', 1, 'intro-id'));
        $section->addElement(Heading::make('Reference', 1, 'ref'));
        $section->addElement(Heading::make('Numbered', 1, '2024 report'));
        $section->addElement($this->link('to ref', 'ref'));

        $names = $this->names($section);

        $this->assertSame(
            ['Intro' => 'intro_id', 'Reference' => 'ref', 'Numbered' => '_2024_report'],
            $names['bookmarks'],
        );
        $this->assertSame(['to ref' => 'ref'], $names['anchors']);
    }

    public function test_ids_in_other_scripts_get_distinct_names(): void
    {
        $section = Section::make('main');
        $section->addElement(Heading::make('Chapter 1', 1, '第一章'));
        $section->addElement(Heading::make('Chapter 2', 1, '第二章'));
        $section->addElement(Heading::make('Summary', 1, 'Заключение'));
        $section->addElement(Heading::make('Size', 1, 'größe-été'));
        $section->addElement($this->link('to chapter 2', '第二章'));

        $names = $this->names($section);

        $this->assertSame(
            ['Chapter 1' => '第一章', 'Chapter 2' => '第二章', 'Summary' => 'Заключение', 'Size' => 'größe_été'],
            $names['bookmarks'],
        );
        $this->assertSame(['to chapter 2' => '第二章'], $names['anchors']);
    }

    public function test_ids_sharing_their_first_forty_characters_get_distinct_names(): void
    {
        $starter = 'frequently-asked-questions-about-pricing-starter';
        $enterprise = 'frequently-asked-questions-about-pricing-enterprise';
        $team = 'frequently-asked-questions-about-pricing-team';

        $section = Section::make('main');
        // A link rendered before its target must still agree with it.
        $section->addElement($this->link('to enterprise', $enterprise));
        $section->addElement(Heading::make('Starter', 2, $starter));
        $section->addElement(Heading::make('Enterprise', 2, $enterprise));
        $section->addElement(Heading::make('Team', 2, $team));
        $section->addElement($this->link('to starter', $starter));
        $section->addElement($this->link('to team', $team));

        $names = $this->names($section);

        $this->assertCount(3, array_unique($names['bookmarks']));
        foreach ($names['bookmarks'] as $name) {
            $this->assertLessThanOrEqual(40, mb_strlen($name));
            $this->assertMatchesRegularExpression('/^[A-Za-z_][A-Za-z0-9_]*$/', $name);
        }

        $this->assertSame($names['bookmarks']['Enterprise'], $names['anchors']['to enterprise']);
        $this->assertSame($names['bookmarks']['Starter'], $names['anchors']['to starter']);
        $this->assertSame($names['bookmarks']['Team'], $names['anchors']['to team']);
    }

    public function test_many_long_ids_sharing_a_prefix_are_named_in_reasonable_time(): void
    {
        // 10,000 ids give as many 40-character names that share their first 36
        // characters. A second id then collides with each of them.
        $prefix = str_repeat('a', 36);
        $section = Section::make('main');
        foreach (['', '-more'] as $end) {
            for ($i = 0; $i < 10000; $i++) {
                $section->addElement(Heading::make('H' . $i . $end, 2, $prefix . sprintf('%04d', $i) . $end));
            }
        }

        $started = hrtime(true);
        $names = $this->names($section)['bookmarks'];
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertCount(20000, $names);
        $this->assertCount(20000, array_unique($names));
        $this->assertSame($prefix . '0000', $names['H0']);
        $this->assertSame(40, max(array_map('strlen', $names)));
        // A few tenths of a second; trying every number again for each
        // name takes about ten.
        $this->assertLessThan(3.0, $seconds);
    }

    public function test_numbered_name_never_takes_the_name_of_another_id(): void
    {
        $section = Section::make('main');
        foreach (['setup_2', 'setup', 'Setup', 'SETUP', 'setup_3', 'setup-2'] as $i => $id) {
            $section->addElement(Heading::make('H' . $i, 1, $id));
        }

        $this->assertSame(
            ['setup_2', 'setup', 'Setup_3', 'SETUP_4', 'setup_3_2', 'setup_2_2'],
            array_values($this->names($section)['bookmarks']),
        );
    }

    public function test_names_differing_only_by_case_or_punctuation_do_not_collide(): void
    {
        // Word compares bookmark names without regard to case.
        $section = Section::make('main');
        $section->addElement(Heading::make('Upper', 1, 'Setup'));
        $section->addElement(Heading::make('Lower', 1, 'setup'));
        $section->addElement(Heading::make('Dash', 1, 'set-up'));
        $section->addElement(Heading::make('Space', 1, 'set up'));
        $section->addElement(Bookmark::make('set.up'));

        $names = array_values($this->names($section)['bookmarks']);

        $this->assertCount(5, $names);
        $this->assertCount(5, array_unique(array_map('mb_strtolower', $names)));
        $this->assertSame('Setup', $names[0]);
        $this->assertSame('set_up', $names[2]);
    }

    public function test_id_that_is_not_utf8_still_gives_a_valid_name(): void
    {
        $section = Section::make('main');
        $section->addElement(Heading::make('Latin-1', 1, "r\xE9sum\xE9"));
        $section->addElement($this->link('to latin-1', "r\xE9sum\xE9"));

        $names = $this->names($section);

        $this->assertSame('r_sum_', $names['bookmarks']['Latin-1']);
        $this->assertSame('r_sum_', $names['anchors']['to latin-1']);
    }

    public function test_fragment_of_an_external_link_is_written_as_it_is(): void
    {
        $section = Section::make('main');
        $section->addElement(Heading::make('Overview', 1, 'overview'));
        $section->addElement($this->link('guide', 'Overview', 'https://example.com/guide'));
        $section->addElement($this->link('one', 'api-keys', 'https://example.com/one'));
        $section->addElement($this->link('two', 'api_keys', 'https://example.com/two'));
        $section->addElement($this->link('hash', '#a&b', 'https://example.com/three'));
        $section->addElement($this->link('empty', '#', 'https://example.com/four'));

        $names = $this->names($section);

        $this->assertSame(['Overview' => 'overview'], $names['bookmarks']);
        $this->assertSame(
            ['guide' => 'Overview', 'one' => 'api-keys', 'two' => 'api_keys', 'hash' => 'a&b'],
            $names['anchors'],
        );
    }

    public function test_fragment_of_an_external_link_does_not_take_a_bookmark_name(): void
    {
        $section = Section::make('main');
        $section->addElement($this->link('elsewhere', 'Install', 'https://example.com/doc'));
        $section->addElement(Heading::make('Install', 1, 'install'));
        $section->addElement($this->link('here', 'install'));

        $names = $this->names($section);

        $this->assertSame(['Install' => 'install'], $names['bookmarks']);
        $this->assertSame(['elsewhere' => 'Install', 'here' => 'install'], $names['anchors']);
    }
}
