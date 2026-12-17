<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Prepares RichTextEditor HTML for dompdf. The editor stores dragged
 * column widths in a <colgroup> (px), which dompdf ignores, so each
 * table's column widths are turned into percentages on its cells. The
 * editor's table spans the full width, so the proportions carry over to
 * the page as-is. Tables marked data-borders="none" in the editor keep
 * their layout but print without lines.
 */
class PdfHtml
{
    public static function tables(?string $html): string
    {
        $html = (string) $html;
        if (stripos($html, '<col') === false && stripos($html, 'data-borders') === false) {
            return $html;
        }

        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__root');
        if (! $root) {
            return $html;
        }

        $xpath = new DOMXPath($doc);
        foreach (iterator_to_array($xpath->query('.//table', $root)) as $table) {
            self::applyColumnWidths($table, $xpath);
            if ($table->getAttribute('data-borders') === 'none') {
                self::removeBorders($table, $xpath);
            }
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    private static function applyColumnWidths(DOMElement $table, DOMXPath $xpath): void
    {
        $colgroups = iterator_to_array($xpath->query('./colgroup', $table));
        if (! $colgroups) {
            return;
        }

        $widths = [];
        foreach ($colgroups as $colgroup) {
            foreach ($xpath->query('./col', $colgroup) as $col) {
                $span = max(1, (int) ($col->getAttribute('span') ?: 1));
                $width = self::width($col);
                for ($i = 0; $i < $span; $i++) {
                    $widths[] = $width;
                }
            }
            $colgroup->parentNode->removeChild($colgroup);
        }

        $known = array_filter($widths, fn ($w) => $w !== null);
        if (! $known) {
            return;
        }
        // A column without a width gets the average of the others.
        $fallback = array_sum($known) / count($known);
        $widths = array_map(fn ($w) => $w ?? $fallback, $widths);
        $total = array_sum($widths);
        if ($total <= 0) {
            return;
        }
        $percents = array_map(fn ($w) => $w / $total * 100, $widths);

        $table->setAttribute('style', self::setStyle($table->getAttribute('style'), [
            'width' => '100%',
            'table-layout' => 'fixed',
        ]));

        foreach ($xpath->query('./tr|./thead/tr|./tbody/tr|./tfoot/tr', $table) as $row) {
            $index = 0;
            foreach ($row->childNodes as $cell) {
                if (! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }
                $span = max(1, (int) ($cell->getAttribute('colspan') ?: 1));
                $slice = array_slice($percents, $index, $span);
                $index += $span;
                if (count($slice) === 0) {
                    continue;
                }
                $cell->setAttribute('style', self::setStyle($cell->getAttribute('style'), [
                    'width' => round(array_sum($slice), 3).'%',
                ]));
            }
        }
    }

    /**
     * A borderless table is a layout aid (e.g. "Nama : ..." rows): no
     * lines, no default header shading (a colour the author picked stays),
     * tighter rows, and the first column flush with the paragraphs.
     */
    private static function removeBorders(DOMElement $table, DOMXPath $xpath): void
    {
        foreach ($xpath->query('./tr|./thead/tr|./tbody/tr|./tfoot/tr', $table) as $row) {
            $first = true;
            foreach ($row->childNodes as $cell) {
                if (! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }
                $style = $cell->getAttribute('style');
                $set = ['border' => 'none', 'padding-top' => '0.6mm', 'padding-bottom' => '0.6mm'];
                if ($first) {
                    $set['padding-left'] = '0';
                }
                if (! preg_match('/(?:^|;)\s*background-color\s*:/i', $style)) {
                    $set['background-color'] = 'transparent';
                }
                $cell->setAttribute('style', self::setStyle($style, $set));
                $first = false;
            }
        }
    }

    /** Width of a <col> in px (or %, treated the same way), null when unset. */
    private static function width(DOMElement $col): ?float
    {
        $value = $col->getAttribute('width');
        if (preg_match('/(?:^|;)\s*width\s*:\s*([\d.]+)\s*(px|%)?/i', $col->getAttribute('style'), $m)) {
            $value = $m[1];
        }

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    /** Sets/overrides the given properties in an inline style. */
    private static function setStyle(string $style, array $set): string
    {
        $kept = [];
        foreach (explode(';', $style) as $declaration) {
            [$property, $value] = array_pad(explode(':', $declaration, 2), 2, '');
            $property = strtolower(trim($property));
            if ($property === '' || trim($value) === '' || array_key_exists($property, $set)) {
                continue;
            }
            $kept[] = $property.': '.trim($value);
        }
        foreach ($set as $property => $value) {
            $kept[] = $property.': '.$value;
        }

        return implode('; ', $kept);
    }
}
