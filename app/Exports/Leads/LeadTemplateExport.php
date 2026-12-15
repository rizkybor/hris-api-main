<?php

namespace App\Exports\Leads;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Template for uploading leads by hand: a sheet to fill + a how-to sheet. */
class LeadTemplateExport implements WithMultipleSheets
{
    public function sheets(): array
    {
        return [new LeadTemplateSheet, new LeadTemplateGuideSheet];
    }
}
