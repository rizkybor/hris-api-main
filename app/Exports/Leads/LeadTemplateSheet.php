<?php

namespace App\Exports\Leads;

use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** The sheet people fill: headers, a status dropdown and text phone cells. */
class LeadTemplateSheet implements WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    public const ROWS = 1000;

    public function headings(): array
    {
        return LeadColumns::TEMPLATE;
    }

    public function columnWidths(): array
    {
        return ['A' => 32, 'B' => 18, 'C' => 18, 'D' => 40, 'E' => 18, 'F' => 28, 'G' => 32, 'H' => 18, 'I' => 50, 'J' => 40, 'K' => 18];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0C51D9']],
            ],
            // Nama Bisnis is the only required column.
            'A1' => ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'B42318']]],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->freezePane('A2');
                $last = self::ROWS + 1;

                $phone = LeadColumns::letter(LeadColumns::TEMPLATE, 'Telepon');
                $sheet->getStyle("{$phone}2:{$phone}{$last}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

                $status = LeadColumns::letter(LeadColumns::TEMPLATE, 'Status Follow-up');
                $validation = $sheet->getCell("{$status}2")->getDataValidation();
                $validation->setType(DataValidation::TYPE_LIST)
                    ->setErrorStyle(DataValidation::STYLE_STOP)
                    ->setAllowBlank(true)
                    ->setShowDropDown(true)
                    ->setShowErrorMessage(true)
                    ->setErrorTitle('Status tidak dikenal')
                    ->setError('Pilih status dari daftar.')
                    ->setFormula1('"'.implode(',', LeadColumns::STATUS_LABELS).'"');
                $validation->setSqref("{$status}2:{$status}{$last}");

                // Sumber: suggestions only, any other text is accepted too.
                $source = LeadColumns::letter(LeadColumns::TEMPLATE, 'Sumber');
                $sourceList = $sheet->getCell("{$source}2")->getDataValidation();
                $sourceList->setType(DataValidation::TYPE_LIST)
                    ->setAllowBlank(true)
                    ->setShowDropDown(true)
                    ->setShowErrorMessage(false)
                    ->setFormula1('"'.implode(',', LeadColumns::SOURCE_LABELS).'"');
                $sourceList->setSqref("{$source}2:{$source}{$last}");

                $sheet->getComment('A1')->getText()->createText('Wajib diisi. Baris tanpa Nama Bisnis dilewati.');
                $sheet->getComment('E1')->getText()->createText('Tulis seperti 0812xxxx. Nomor HP bisa langsung dihubungi lewat WhatsApp.');
                $sheet->getComment('K1')->getText()->createText('Opsional. Dari mana lead ini didapat, mis. Referensi atau Event/Pameran. Kosong = Impor (atau Google Maps bila ada link).');
                $sheet->getComment('J1')->getText()->createText('Opsional. Link dari Google Maps membuat upload ulang tidak membuat data dobel.');
            },
        ];
    }

    public function title(): string
    {
        return 'Leads';
    }
}
