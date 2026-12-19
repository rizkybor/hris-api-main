<?php

namespace App\Exports\Leads;

use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Leads as shown in the list (same filters and order). The headers match
 * the importer, so the file can be edited and uploaded back.
 */
class LeadsExport extends DefaultValueBinder implements FromQuery, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles, WithTitle
{
    private array $textColumns;

    public function __construct(private Builder $query)
    {
        $this->textColumns = array_map(fn ($h) => LeadColumns::letter(LeadColumns::EXPORT, $h), LeadColumns::TEXT_COLUMNS);
    }

    public function query()
    {
        return $this->query;
    }

    public function headings(): array
    {
        return LeadColumns::EXPORT;
    }

    /** @param  Lead  $lead */
    public function map($lead): array
    {
        $date = fn ($value) => $value?->timezone('Asia/Jakarta')->format('Y-m-d H:i');

        return [
            $lead->name,
            $lead->category,
            $lead->location,
            $lead->address,
            $lead->phone,
            $lead->email,
            $lead->website,
            LeadColumns::STATUS_LABELS[$lead->status] ?? $lead->status,
            $lead->notes,
            $lead->maps_url,
            LeadColumns::SOURCE_LABELS[$lead->source] ?? $lead->source,
            $lead->rating,
            $lead->review_count,
            $lead->business_status,
            $lead->place_id,
            $date($lead->first_seen_at),
            $date($lead->last_seen_at),
            $date($lead->status_changed_at),
            $lead->client?->name,
            $lead->status === 'not_interested' ? implode(' — ', array_filter([LeadColumns::LOST_REASON_LABELS[$lead->lost_reason] ?? $lead->lost_reason, $lead->lost_note])) : null,
        ];
    }

    /** Phone numbers and place ids stay text: no lost leading zero, no 6.28E+11. */
    public function bindValue(Cell $cell, $value)
    {
        if ($value !== null && in_array($cell->getColumn(), $this->textColumns, true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnWidths(): array
    {
        return ['A' => 32, 'B' => 18, 'C' => 18, 'D' => 40, 'E' => 18, 'F' => 28, 'G' => 32, 'H' => 18, 'I' => 50, 'J' => 40, 'K' => 18,
            'L' => 9, 'M' => 14, 'N' => 20, 'O' => 30, 'P' => 18, 'Q' => 18, 'R' => 18, 'S' => 24, 'T' => 40];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0C51D9']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->freezePane('B2');
                $sheet->setAutoFilter($sheet->calculateWorksheetDimension());
                $sheet->getStyle('A:T')->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
                $sheet->getStyle('I:I')->getAlignment()->setWrapText(true);
            },
        ];
    }

    public function title(): string
    {
        return 'Leads';
    }
}
