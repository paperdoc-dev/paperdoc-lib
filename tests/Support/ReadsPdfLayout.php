<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

/**
 * Reads back what a generated PDF draws, page by page: texts with their
 * position, font and size, rectangles, images and link areas. Layout tests
 * assert on this rather than on the order of the drawing operators.
 */
trait ReadsPdfLayout
{
    /**
     * @return list<array{
     *     texts: list<array{x: float, y: float, font: string, size: float, text: string}>,
     *     rects: list<array{x: float, y: float, w: float, h: float}>,
     *     images: list<array{x: float, y: float, w: float, h: float}>,
     *     lines: list<array{x1: float, y1: float, x2: float, y2: float}>,
     *     links: list<array{x1: float, y1: float, x2: float, y2: float, uri: string}>
     * }>
     */
    private function pdfPages(string $pdf): array
    {
        preg_match_all('/^(\d+) 0 obj\n(.*?)\nendobj/ms', $pdf, $m, PREG_SET_ORDER);
        $objects = [];

        foreach ($m as [, $number, $body]) {
            $objects[(int) $number] = $body;
        }

        preg_match('/\/Type \/Pages \/Kids \[([^\]]*)\]/', $pdf, $kids);
        preg_match_all('/(\d+) 0 R/', $kids[1] ?? '', $refs);
        $pages = [];

        foreach ($refs[1] as $ref) {
            $page = $objects[(int) $ref];

            if (preg_match('/\/Contents (\d+) 0 R/', $page, $contents) !== 1) {
                throw new \UnexpectedValueException("Page object $ref has no content stream.");
            }

            $pages[] = $this->readPdfPage($this->pdfStream($objects[(int) $contents[1]]), $page, $objects);
        }

        return $pages;
    }

    /**
     * Content of a stream object. Its end is where /Length puts it: the data
     * may well finish with a line feed of its own.
     */
    private function pdfStream(string $object): string
    {
        if (preg_match('/\A<<(.*?)>>\r?\nstream\r?\n/s', $object, $m) !== 1
            || preg_match('/\/Length (\d+)/', $m[1], $length) !== 1) {
            throw new \UnexpectedValueException('Not a stream object: ' . substr($object, 0, 80));
        }

        $data = substr($object, strlen($m[0]), (int) $length[1]);

        if (! str_contains($m[1], '/FlateDecode')) {
            return $data;
        }

        $content = @gzuncompress($data);

        // Read as an empty page, it would satisfy any test that loops over
        // the texts.
        return $content !== false
            ? $content
            : throw new \UnexpectedValueException('A content stream cannot be decompressed.');
    }

    /**
     * @param array<int, string> $objects
     * @return array{
     *     texts: list<array{x: float, y: float, font: string, size: float, text: string}>,
     *     rects: list<array{x: float, y: float, w: float, h: float}>,
     *     images: list<array{x: float, y: float, w: float, h: float}>,
     *     lines: list<array{x1: float, y1: float, x2: float, y2: float}>,
     *     links: list<array{x1: float, y1: float, x2: float, y2: float, uri: string}>
     * }
     */
    private function readPdfPage(string $content, string $page, array $objects): array
    {
        $n = '(-?[\d.]+)';
        $result = ['texts' => [], 'rects' => [], 'images' => [], 'lines' => [], 'links' => []];

        preg_match_all('/\/(F\d+) (\d+) 0 R/', $page, $m, PREG_SET_ORDER);
        $fonts = [];

        foreach ($m as [, $name, $object]) {
            $fonts[$name] = preg_match('/\/BaseFont \/([^\/\s]+)/', $objects[(int) $object], $b) === 1 ? $b[1] : '';
        }

        preg_match_all(
            "/BT\\n.*?\\/(F\\d+) $n Tf\\n.*?$n $n Td\\n\\(((?:\\\\.|[^\\\\)])*)\\) Tj/s",
            $content,
            $m,
            PREG_SET_ORDER,
        );

        foreach ($m as [, $font, $size, $x, $y, $literal]) {
            $result['texts'][] = [
                'x'    => (float) $x,
                'y'    => (float) $y,
                'font' => $fonts[$font] ?? '',
                'size' => (float) $size,
                'text' => mb_convert_encoding(stripslashes($literal), 'UTF-8', 'Windows-1252'),
            ];
        }

        preg_match_all("/^$n $n $n $n re$/m", $content, $m, PREG_SET_ORDER);

        foreach ($m as [, $x, $y, $w, $h]) {
            $result['rects'][] = ['x' => (float) $x, 'y' => (float) $y, 'w' => (float) $w, 'h' => (float) $h];
        }

        preg_match_all("/^$n 0 0 $n $n $n cm\\n\\/Im\\d+ Do/m", $content, $m, PREG_SET_ORDER);

        foreach ($m as [, $w, $h, $x, $y]) {
            $result['images'][] = ['x' => (float) $x, 'y' => (float) $y, 'w' => (float) $w, 'h' => (float) $h];
        }

        preg_match_all("/^$n $n m $n $n l S$/m", $content, $m, PREG_SET_ORDER);

        foreach ($m as [, $x1, $y1, $x2, $y2]) {
            $result['lines'][] = ['x1' => (float) $x1, 'y1' => (float) $y1, 'x2' => (float) $x2, 'y2' => (float) $y2];
        }

        if (preg_match('/\/Annots \[([^\]]*)\]/', $page, $annots) === 1) {
            preg_match_all('/(\d+) 0 R/', $annots[1], $refs);

            foreach ($refs[1] as $ref) {
                if (preg_match("/\\/Rect \\[$n $n $n $n\\]/", $objects[(int) $ref], $r) !== 1) {
                    throw new \UnexpectedValueException("Annotation $ref has no rectangle.");
                }

                preg_match('/\/URI \((.*?)\) >>/', $objects[(int) $ref], $uri);
                $result['links'][] = [
                    'x1' => (float) $r[1], 'y1' => (float) $r[2],
                    'x2' => (float) $r[3], 'y2' => (float) $r[4],
                    'uri' => $uri[1] ?? '',
                ];
            }
        }

        return $result;
    }

    /**
     * The text of each line of a page, top to bottom: the pieces that share
     * a baseline, joined in the order they were drawn.
     *
     * @param array{texts: list<array{x: float, y: float, font: string, size: float, text: string}>} $page
     * @return list<string>
     */
    private function pdfLines(array $page): array
    {
        $lines = [];

        foreach ($page['texts'] as $text) {
            $key = sprintf('%09.2F', $text['y']);
            $lines[$key] = ($lines[$key] ?? '') . $text['text'];
        }

        krsort($lines);

        return array_values(array_map('trim', $lines));
    }
}
