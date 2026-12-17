<?php

use App\Support\HtmlSanitizer;
use App\Support\PdfHtml;

$table = '<table style="table-layout: fixed;"><colgroup><col style="width: 160px;"><col style="width: 40px;"><col style="width: 600px;"></colgroup>'
    .'<tbody><tr><td>Nama</td><td>:</td><td style="text-align: left; width: 10px">Aldi</td></tr>'
    .'<tr><td colspan="2">Gabung</td><td>Direktur</td></tr></tbody></table>';

it('keeps editor column widths when the HTML is sanitized', function () use ($table) {
    $clean = HtmlSanitizer::clean($table);

    expect($clean)->toContain('<colgroup>')
        ->toContain('<col style="width: 160px">')
        ->toContain('table-layout: fixed');
});

it('turns colgroup widths into cell percentages for dompdf', function () use ($table) {
    $html = PdfHtml::tables($table);

    expect($html)->not->toContain('colgroup')
        ->toContain('<table style="width: 100%; table-layout: fixed">')
        ->toContain('<td style="width: 20%">Nama</td>')
        ->toContain('<td style="width: 5%">:</td>')
        ->toContain('<td style="text-align: left; width: 75%">Aldi</td>')
        ->toContain('<td colspan="2" style="width: 25%">Gabung</td>');
});

it('leaves HTML without column widths untouched', function () {
    $html = '<p>Teks</p><table><tr><td>A</td></tr></table>';

    expect(PdfHtml::tables($html))->toBe($html)
        ->and(PdfHtml::tables(null))->toBe('');
});

it('keeps a borderless table marker through sanitizing, nothing else', function () {
    expect(HtmlSanitizer::clean('<table data-borders="none"><tr><td>A</td></tr></table>'))->toContain('data-borders="none"')
        ->and(HtmlSanitizer::clean('<table data-borders="x" data-foo="1"><tr><td>A</td></tr></table>'))->not->toContain('data-');
});

it('prints borderless tables without lines and leaves other tables alone', function () {
    $html = '<table data-borders="none"><tr><th>Nama</th><td style="background-color: #ff0">:</td></tr></table>'
        .'<table><tr><td>Garis</td></tr></table>';

    $out = PdfHtml::tables($html);

    expect($out)->toContain('<th style="border: none; padding-top: 0.6mm; padding-bottom: 0.6mm; padding-left: 0; background-color: transparent">Nama</th>')
        ->toContain('<td style="background-color: #ff0; border: none; padding-top: 0.6mm; padding-bottom: 0.6mm">:</td>')
        ->toContain('<table><tr><td>Garis</td></tr></table>');
});

it('keeps line and paragraph spacing chosen in the editor', function () {
    expect(HtmlSanitizer::clean('<p style="line-height: 1.15; margin-bottom: 0pt; position: absolute">A</p>'))
        ->toBe('<p style="line-height: 1.15; margin-bottom: 0pt">A</p>');
});
