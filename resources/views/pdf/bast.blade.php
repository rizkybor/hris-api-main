<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @include('pdf.partials.style-letterhead')
    @php
        // Same letterhead (kop surat) as every other letter: the Primary /
        // Secondary artwork picked in the letter form, with the same page
        // margins letter.blade.php uses (see its notes for the dompdf
        // quirks behind $topMargin, .letterhead's negative top and .page's
        // -25mm margin-top).
        $letterTemplate = ($letter->template ?: 'primary') === 'secondary' ? 'secondary' : 'primary';
        $topMargin = $letterTemplate === 'secondary' ? 54 : 44;
    @endphp
    <style>
        @page { margin: {{ $topMargin }}mm 0 6mm 0; }
        .letterhead { position: fixed; top: -{{ $topMargin }}mm; left: 0; width: 210mm; height: 297mm; z-index: -1; }
        .cancelled-stamp { top: {{ 120 - $topMargin }}mm; left: 40mm; }

        /* style-letterhead.blade.php's shared .page padding is asymmetric
           (26mm left, 18mm right), so the whole content box -- not just
           centered text like the title/company block above, every
           paragraph and table too -- sits shifted right of the physical
           page center. Overridden here with the average of the two so
           total content width is unchanged, just actually centered. */
        .page { position: relative; z-index: 1; margin-top: -25mm; padding-left: 22mm; padding-right: 22mm; }

        .body-content table { width: 100%; border-collapse: collapse; margin: 3mm 0; }
        .body-content table td, .body-content table th { border: 1px solid #94a3b8; padding: 4px 6px; }
        .body-content table th { background-color: #eef2ff; font-weight: bold; }
        .body-content table p { margin: 0; }
        .body-content ul, .body-content ol { margin: 0 0 3mm 0; padding-left: 18px; }
        .body-content blockquote { margin: 3mm 0; padding-left: 8px; border-left: 3px solid #cbd5e1; color: #475569; }
        /* Matches the Rich Text Editor's own Title/Subtitle/Heading/Sub
           Heading style menu so the PDF output is WYSIWYG. */
        .body-content h1 { font-size: 17pt; font-weight: bold; margin: 0 0 3mm 0; }
        .body-content h2 { font-size: 12.5pt; font-weight: normal; color: #6b7280; margin: -2mm 0 3mm 0; }
        .body-content h3 { font-size: 12.5pt; font-weight: bold; margin: 0 0 3mm 0; }
        .body-content h4 { font-size: 11.5pt; font-weight: bold; color: #374151; margin: 0 0 3mm 0; }
    </style>
</head>
<body>
    <img class="letterhead" src="{{ public_path('images/template-letter-'.$letterTemplate.'.png') }}">
    @if($letter->status === 'cancelled')
        <div class="cancelled-stamp">DIBATALKAN</div>
    @endif

    <div class="page">
        <p style="text-align: center; font-weight: bold; font-size: 12.5pt; margin: -7mm 0 1mm 0;">BERITA ACARA SERAH TERIMA</p>
        <p style="text-align: center; margin: 0 0 8mm 0;">Nomor: {{ $letter->letter_number }}</p>

        <div class="body-content" style="text-align: justify; line-height: 1.6; margin-bottom: {{ $letter->items ? '6mm' : '14mm' }};">
            {{-- RichTextEditor bodies are already HTML (wrapped in <p> tags etc.) and render as-is.
                 Older letters saved before the rich text editor was added are plain text, so they
                 still need escaping + nl2br to preserve line breaks without showing raw tags. --}}
            @if(str_contains($letter->body, '<'))
                {!! \App\Support\PdfHtml::tables($letter->body) !!}
            @else
                {!! nl2br(e($letter->body)) !!}
            @endif
        </div>

        @if($letter->items)
            @php
                $hasPricing = collect($letter->items)->sum('price') > 0;
            @endphp
            <table class="doc-table" style="margin-bottom: 14mm;">
                <thead>
                    <tr>
                        <th class="c" style="width: 6%;">No</th>
                        <th style="{{ $hasPricing ? 'width: 28%;' : 'width: 50%;' }}">Deskripsi</th>
                        <th style="{{ $hasPricing ? 'width: 32%;' : 'width: 32%;' }}">Keterangan</th>
                        <th class="c" colspan="2" style="{{ $hasPricing ? 'width: 11%;' : 'width: 12%;' }}">Qty</th>
                        @if($hasPricing)
                            <th class="r" style="width: 23%;">Harga</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($letter->items as $index => $item)
                        <tr>
                            <td class="c">{{ $index + 1 }}</td>
                            <td>{{ $item['description'] }}</td>
                            <td>{!! nl2br(e($item['specification'] ?? '')) !!}</td>
                            @php([$qn, $qu] = \App\Helpers\QtyHelper::split($item['qty'] ?? null))
                            @if($qn !== null)
                                <td class="qn" style="width: 4%;">{{ $qn }}</td>
                                <td class="qu" style="width: 7%;">{{ $qu }}</td>
                            @else
                                <td class="c" colspan="2">{{ $qu !== '' ? $qu : '-' }}</td>
                            @endif
                            @if($hasPricing)
                                <td class="money"><span class="rp">Rp.</span>{{ number_format($item['price'] ?? 0, 0, ',', '.') }}</td>
                            @endif
                        </tr>
                    @endforeach
                    @if($hasPricing)
                        <tr>
                            <td colspan="5" style="text-align: right; font-weight: bold; background: #0c51d9; color: #fff;">Total</td>
                            <td class="money" style="font-weight: bold; background: #0c51d9; color: #fff;"><span class="rp">Rp.</span>{{ number_format(collect($letter->items)->sum('price'), 0, ',', '.') }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        @endif

        @php($dateLine = 'Tangerang Selatan, '.$letter->date->locale('id')->translatedFormat('d F Y'))

        {{-- "Tanda Tangan Dua Pihak" in the letter form fills second_party_name:
             then both parties sign side by side, otherwise only the company. --}}
        @if($letter->second_party_name)
            <div style="page-break-inside: avoid;">
                <p style="margin: 0 0 4mm 0; text-align: center;">{{ $dateLine }}</p>
                <table>
                    <tr>
                        <td style="border: none; width: 50%; text-align: left; vertical-align: top;">
                            <p style="margin: 0;">PIHAK PERTAMA</p>
                            <p style="margin: 0; font-weight: bold;">PT. Jendela Cakra Digital</p>
                            @include('pdf.partials.signature', ['name' => $letter->signatory_name, 'enabled' => $letter->use_signature])
                            <p style="margin: 0; font-weight: bold;">{{ \App\Support\SignatoryName::format($letter->signatory_name) ?? '________________________' }}</p>
                            <p style="margin: 0;">{{ $letter->signatory_title ?: 'Direktur Utama' }}</p>
                        </td>
                        <td style="border: none; width: 50%; text-align: right; vertical-align: top;">
                            <p style="margin: 0;">PIHAK KEDUA</p>
                            <p style="margin: 0; font-weight: bold;">{{ $letter->second_party_name }}</p>
                            <div style="height: 20mm;"></div>
                            <p style="margin: 0; font-weight: bold;">{{ \App\Support\SignatoryName::format($letter->second_party_signatory_name) ?? '________________________' }}</p>
                            <p style="margin: 0;">{{ $letter->second_party_signatory_title ?? '' }}</p>
                        </td>
                    </tr>
                </table>
            </div>
        @else
            <table>
                <tr>
                    <td style="border: none; width: 55%;"></td>
                    <td style="border: none; width: 45%; text-align: center;">
                        <p style="margin: 0;">{{ $dateLine }}</p>
                        <p style="margin: 0;">Direktur Utama,</p>
                        @include('pdf.partials.signature', ['name' => $letter->signatory_name, 'enabled' => $letter->use_signature])
                        <p style="margin: 0; font-weight: bold;">{{ \App\Support\SignatoryName::format($letter->signatory_name) ?? '________________________' }}</p>
                    </td>
                </tr>
            </table>
        @endif
    </div>
</body>
</html>
