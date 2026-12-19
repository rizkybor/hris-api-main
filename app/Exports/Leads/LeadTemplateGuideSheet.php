<?php

namespace App\Exports\Leads;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LeadTemplateGuideSheet implements FromArray, WithColumnWidths, WithStyles, WithTitle
{
    public function array(): array
    {
        return [
            ['Petunjuk pengisian template Leads', ''],
            ['', ''],
            ['Kolom', 'Keterangan'],
            ['Nama Bisnis', 'Wajib. Baris tanpa nama dilewati saat upload.'],
            ['Kategori', 'Mis. Klinik Gigi. Sama dengan label kategori di Pencarian & Pengaturan supaya template pesannya ikut.'],
            ['Area', 'Mis. Jakarta Selatan.'],
            ['Alamat', 'Opsional.'],
            ['Telepon', 'Tulis dengan 0 di depan (0812xxxx). Nomor HP otomatis bisa di-WhatsApp.'],
            ['Email', 'Opsional. Email yang tidak valid diabaikan.'],
            ['URL Website', 'Kosongkan bila belum punya. Link Instagram/Tokopedia/Linktree tetap dihitung belum punya website.'],
            ['Status Follow-up', 'Pilih dari dropdown: '.implode(', ', LeadColumns::STATUS_LABELS).'. Kosong = Belum dihubungi.'],
            ['Catatan', 'Opsional.'],
            ['Link Google Maps', 'Opsional, tapi disarankan: lead dengan link yang sama tidak akan dobel saat diupload ulang.'],
            ['Sumber', 'Opsional. Pilih dari dropdown ('.implode(', ', LeadColumns::SOURCE_LABELS).') atau tulis sendiri, mis. nama event. Kosong = Impor, atau Google Maps bila ada link. Sumber lead lama tidak tertimpa.'],
            ['', ''],
            ['Upload', 'Simpan file ini (.xlsx) lalu upload di Pencari Leads > Upload. File hasil Export Leads juga bisa diedit dan diupload ulang.'],
            ['Data lama', 'Lead yang sudah ada dicocokkan lewat Link Google Maps (atau nama + telepon + alamat bila tanpa link). Status follow-up dan catatan di backoffice tidak tertimpa.'],
        ];
    }

    public function columnWidths(): array
    {
        return ['A' => 22, 'B' => 110];
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('B:B')->getAlignment()->setWrapText(true);

        return [
            1 => ['font' => ['bold' => true, 'size' => 14]],
            3 => ['font' => ['bold' => true]],
            'A4:A16' => ['font' => ['bold' => true]],
        ];
    }

    public function title(): string
    {
        return 'Petunjuk';
    }
}
