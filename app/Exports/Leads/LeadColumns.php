<?php

namespace App\Exports\Leads;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Column headers shared by the leads export, the import template and the
 * importer (LeadCsvImportService::HEADERS reads the same labels), so an
 * exported file can be edited and uploaded again as it is.
 */
class LeadColumns
{
    public const STATUS_LABELS = [
        'new' => 'Belum dihubungi',
        'contacted' => 'Sudah dihubungi',
        'interested' => 'Tertarik',
        'qualified' => 'Berkualitas',
        'proposal' => 'Penawaran/Demo',
        'deal' => 'Deal',
        'not_interested' => 'Tidak tertarik',
    ];

    /** Columns a person fills in the template, in order. */
    public const TEMPLATE = [
        'Nama Bisnis', 'Kategori', 'Area', 'Alamat', 'Telepon', 'Email', 'URL Website',
        'Status Follow-up', 'Catatan', 'Link Google Maps',
    ];

    /** Export = the template columns plus what Google Maps / the backoffice adds. */
    public const EXPORT = [
        ...self::TEMPLATE,
        'Rating', 'Jumlah Ulasan', 'Status Bisnis', 'Place ID', 'Pertama Ditemukan', 'Terakhir Terlihat', 'Status Diubah', 'Client',
    ];

    /** Columns kept as text in Excel (leading zeros, long ids). */
    public const TEXT_COLUMNS = ['Telepon', 'Place ID'];

    /** Excel column letter of a header, e.g. "Telepon" => "E". */
    public static function letter(array $columns, string $header): string
    {
        return Coordinate::stringFromColumnIndex(array_search($header, $columns, true) + 1);
    }
}
