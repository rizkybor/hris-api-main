<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @include('pdf.partials.report-style')
    <style>
        .photo { width: 32mm; height: auto; margin-top: 1.5mm; border: 0.4pt solid #cbd2d9; }
        table.shots { width: auto; margin-top: 2mm; border-collapse: collapse; }
        table.shots td { width: 32mm; padding: 0 3mm 0 0; border: 0; vertical-align: top; }
        table.shots .photo { width: 29mm; margin-top: 0.8mm; }
        .shot-empty { width: 26mm; margin: 0.8mm 0 0; padding: 4mm 1.5mm; border: 0.5pt dashed #cbd2d9; font-size: 7.5pt; line-height: 1.3; color: #7b8794; text-align: center; }
        .shot-label { margin: 0; font-size: 7.5pt; font-weight: bold; letter-spacing: 0.4pt; text-transform: uppercase; color: #52606d; }
        .sign td { padding: 0; vertical-align: top; }
        .cancelled { color: #7b8794; font-weight: bold; }
        .sign .line { border-top: 0.6pt solid #1f2933; display: inline-block; min-width: 55mm; padding-top: 1mm; }
    </style>
</head>
<body>
{{-- Keep to the multi-line PHP block form in this view: Blade mis-parses a
     file that mixes it with the one-line form. --}}
@php
    $fmt = fn ($date, $pattern = 'd F Y') => $date ? \Carbon\Carbon::parse($date)->locale('id')->translatedFormat($pattern) : '—';
    $statusLabel = ['scheduled' => 'Terjadwal', 'in_progress' => 'Berjalan', 'passed' => 'Lulus', 'revision' => 'Perlu revisi'];
    $statusTone = ['passed' => 'ok', 'revision' => 'warn'];
    $items = $uat->locations->flatMap(fn ($location) => $location->items);
    $findings = $items->where('type', 'finding')->count();
    $notes = $items->where('type', 'note')->count();
    $resolved = $items->where('is_resolved', true)->count();
    // Cancelled findings/notes stay listed but are out of the count.
    $cancelled = $items->where('is_cancelled', true)->count();
    $active = $items->count() - $cancelled;
    $planned = $project->uat_rounds_planned;
    $placeName = fn ($place, $n) => $place->location ?: 'Sesi '.$n;
    $isRevision = $kind === 'revision';
    $open = $active - $resolved;
    $section = 0;
@endphp

    @include('pdf.partials.report-masthead', ['docType' => $isRevision ? 'Laporan Hasil Revisi UAT' : 'Laporan Hasil UAT', 'docDate' => $generatedAt])

    <p class="doc-title">{{ $isRevision ? 'Hasil Revisi' : 'Hasil' }} User Acceptance Test (UAT) ke-{{ $uat->round }}</p>
    <p class="doc-subtitle">{{ $project->name }}@if($project->client) &middot; {{ $project->client->name }}@endif</p>
    <p class="doc-meta">
        Tanggal <strong>{{ $fmt($uat->date) }}</strong>
        &nbsp;&middot;&nbsp; Hasil <strong class="{{ $statusTone[$uat->status] ?? '' }}">{{ $statusLabel[$uat->status] ?? $uat->status }}</strong>
        @if($planned)&nbsp;&middot;&nbsp; UAT <strong>{{ $uat->round }} dari {{ $planned }}</strong> sesuai kesepakatan @endif
    </p>

    {{-- Ringkasan --}}
    <h2><span class="n">{{ ++$section }}.</span>Ringkasan</h2>
    <table class="figures">
        <tr>
            @if($isRevision)
                <td style="width: 25%;"><p class="figure">{{ $active }}</p><p class="figure-label">Temuan &amp; catatan</p></td>
                <td style="width: 25%;"><p class="figure ok">{{ $resolved }}</p><p class="figure-label">Sudah direvisi / diupdate</p></td>
                <td style="width: 25%;"><p class="figure {{ $open ? 'warn' : '' }}">{{ $open }}</p><p class="figure-label">Masih dalam proses</p></td>
                <td style="width: 25%;"><p class="figure">{{ $active ? round($resolved / $active * 100) : 0 }}%</p><p class="figure-label">Penyelesaian</p></td>
            @else
                <td style="width: 25%;"><p class="figure">{{ $findings }}</p><p class="figure-label">Temuan</p></td>
                <td style="width: 25%;"><p class="figure">{{ $notes }}</p><p class="figure-label">Catatan</p></td>
                <td style="width: 25%;"><p class="figure">{{ $uat->locations->count() }}</p><p class="figure-label">Sesi</p></td>
                <td style="width: 25%;"><p class="figure {{ $statusTone[$uat->status] ?? '' }}" style="font-size: 13pt;">{{ $statusLabel[$uat->status] ?? $uat->status }}</p><p class="figure-label">Hasil UAT</p></td>
            @endif
        </tr>
    </table>
    @if($uat->notes || $cancelled)
        <table class="facts" style="margin-top: 5mm;">
            @if($uat->notes)<tr><td class="k">Kesimpulan</td><td class="v" style="white-space: pre-line;">{{ $uat->notes }}</td></tr>@endif
            @if($cancelled)<tr><td class="k">Dibatalkan</td><td class="v">{{ $cancelled }} temuan/catatan dibatalkan{{ $isRevision ? ' dan tidak dihitung dalam penyelesaian' : '' }} (rinciannya ada di tabel).</td></tr>@endif
        </table>
    @endif

    {{-- Sesi & lokasi --}}
    <h2><span class="n">{{ ++$section }}.</span>Sesi &amp; Lokasi</h2>
    <table class="data">
        <thead>
            <tr>
                <th style="width: 8%;">Sesi</th>
                <th style="width: 30%;">Lokasi</th>
                <th style="width: 20%;">Waktu</th>
                <th style="width: 26%;">Peserta</th>
                <th class="c" style="width: 8%;">Temuan</th>
                <th class="c" style="width: 8%;">Catatan</th>
            </tr>
        </thead>
        <tbody>
            @foreach($uat->locations as $place)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $place->location ?: '—' }}</td>
                    <td>{{ $fmt($place->held_on ?? $uat->date, 'd M Y') }}@if($place->start_time)<br><span class="small muted">Pukul {{ $place->start_time }}</span>@endif</td>
                    <td>{{ $place->participants ?: '—' }}</td>
                    <td class="c">{{ $place->items->where('type', 'finding')->count() }}</td>
                    <td class="c">{{ $place->items->where('type', 'note')->count() }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- One section per session --}}
    @foreach($uat->locations as $place)
        <h2><span class="n">{{ ++$section }}.</span>{{ $isRevision ? 'Hasil Revisi' : 'Temuan & Catatan' }} — {{ $placeName($place, $loop->iteration) }}</h2>
        @if($place->items->count())
            <table class="data">
                <thead>
                    <tr>
                        <th style="width: 6%;">No</th>
                        <th style="width: 12%;">Jenis</th>
                        <th style="width: 22%;">Fitur / Menu</th>
                        <th style="width: {{ $isRevision ? '40%' : '60%' }};">Uraian</th>
                        @if($isRevision)<th style="width: 20%;">Status revisi</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($place->items as $item)
                        <tr>
                            <td class="muted">{{ $loop->iteration }}</td>
                            <td class="{{ $item->type === 'finding' ? 'warn' : 'muted' }}">{{ $item->type === 'finding' ? 'Temuan' : 'Catatan' }}</td>
                            <td>
                                @if($item->feature || $item->menu)
                                    {{ $item->feature ?: '—' }}@if($item->menu)<br><span class="small muted">Menu: {{ $item->menu }}</span>@endif
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                            <td>
                                <span class="{{ $item->is_cancelled ? 'muted' : '' }}">{{ $item->description }}</span>
                                @if($item->is_cancelled)
                                    {{-- Called off: kept on record with its reason, no photos --}}
                                    @if(! $isRevision)
                                        <br><span class="small cancelled">Dibatalkan</span>@if($item->cancel_note)<span class="small muted"> &mdash; {{ $item->cancel_note }}</span>@endif
                                    @endif
                                @elseif($isRevision)
                                    {{-- Before (from the UAT) and after (the revision proof); a missing side says why --}}
                                    @php
                                        $hasBefore = isset($photos[$item->id]['before']) || ($item->evidence_path && $item->evidence_kind === 'file');
                                        $hasAfter = isset($photos[$item->id]['after']) || ($item->photo_path && $item->photo_kind === 'file');
                                        $doneWord = $item->type === 'finding' ? 'direvisi' : 'diupdate';
                                    @endphp
                                    @if($hasBefore || $hasAfter)
                                        <table class="shots">
                                            <tr>
                                                <td>
                                                    <p class="shot-label">Sebelum</p>
                                                    @if(isset($photos[$item->id]['before']))
                                                        <img class="photo" src="{{ $photos[$item->id]['before'] }}">
                                                    @elseif($hasBefore)
                                                        <p class="shot-empty">Lampiran PDF: {{ $item->evidence_name }}</p>
                                                    @else
                                                        <p class="shot-empty">Tidak ada foto saat UAT</p>
                                                    @endif
                                                </td>
                                                <td>
                                                    <p class="shot-label">Sesudah</p>
                                                    @if(isset($photos[$item->id]['after']))
                                                        <img class="photo" src="{{ $photos[$item->id]['after'] }}">
                                                    @elseif($hasAfter)
                                                        <p class="shot-empty">Lampiran PDF: {{ $item->photo_name }}</p>
                                                    @elseif($item->is_resolved)
                                                        <p class="shot-empty">Tanpa bukti foto &mdash; sudah {{ $doneWord }}</p>
                                                    @else
                                                        <p class="shot-empty">Belum ada bukti revisi</p>
                                                    @endif
                                                </td>
                                            </tr>
                                        </table>
                                    @else
                                        <br><span class="small muted">Tanpa foto sebelum &amp; sesudah{{ $item->is_resolved ? '; sudah '.$doneWord.' tanpa bukti foto' : '' }}</span>
                                    @endif
                                @elseif(isset($photos[$item->id]['before']))
                                    <br><img class="photo" src="{{ $photos[$item->id]['before'] }}">
                                @elseif($item->evidence_path && $item->evidence_kind === 'file')
                                    <br><span class="small muted">Lampiran: {{ $item->evidence_name }}</span>
                                @endif
                            </td>
                            @if($isRevision)
                                <td class="{{ $item->is_cancelled ? 'cancelled' : ($item->is_resolved ? 'ok' : 'warn') }}">
                                    @if($item->is_cancelled)
                                        Dibatalkan
                                        @if($item->cancelled_at)<br><span class="small muted">{{ $fmt($item->cancelled_at->copy()->tz('Asia/Jakarta'), 'd M Y') }}</span>@endif
                                        @if($item->cancel_note)<br><span class="small muted">{{ $item->cancel_note }}</span>@endif
                                    @elseif($item->is_resolved)
                                        {{ $item->type === 'finding' ? 'Sudah direvisi' : 'Sudah diupdate' }}
                                        @if($item->resolved_at)<br><span class="small muted">{{ $fmt($item->resolved_at->copy()->tz('Asia/Jakarta'), 'd M Y') }}</span>@endif
                                    @else
                                        Dalam proses
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="muted">Tidak ada temuan maupun catatan pada sesi ini.</p>
        @endif
    @endforeach

    {{-- Pengesahan: our side on the left (optionally with a scanned signature), the client's on the right --}}
    @php
        $preparedName = $signer['name'] ?? $project->projectLeader?->user?->name;
        $preparedTitle = $signer['name'] ? ($signer['title'] ?: null) : ($project->projectLeader?->user?->name ? 'Pemimpin Proyek' : null);
    @endphp
    <table class="sign" style="margin-top: 14mm; page-break-inside: avoid;">
        <tr>
            <td style="width: 50%;">
                <p>Disiapkan oleh,</p>
                <p style="font-weight: bold;">PT. Jendela Cakra Digital</p>
                @include('pdf.partials.signature', ['name' => $preparedName, 'enabled' => $signer['use_signature'] ?? false, 'space' => 20])
                <p class="line">{{ $preparedName ?: ' ' }}</p>
                <p class="muted">{{ $preparedName ? ($preparedTitle ?: ' ') : 'Nama & jabatan' }}</p>
            </td>
            <td style="width: 50%; text-align: right;">
                <p>{{ $isRevision ? 'Diperiksa dan disetujui oleh,' : 'Diketahui oleh,' }}</p>
                <p style="font-weight: bold;">{{ $project->client?->name ?? 'Klien' }}</p>
                <div style="height: 20mm;"></div>
                <p class="line">{{ $project->client?->pic_name ?? ' ' }}</p>
                <p class="muted">{{ $project->client?->pic_name ? 'PIC Klien' : 'Nama & jabatan' }}</p>
            </td>
        </tr>
    </table>
</body>
</html>
