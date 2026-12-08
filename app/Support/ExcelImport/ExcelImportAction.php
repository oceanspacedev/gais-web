<?php

namespace App\Support\ExcelImport;

use App\Support\ExcelImport\Concerns\HasExcelImportAction;
use Filament\Actions\Action;

class ExcelImportAction extends Action
{
    use HasExcelImportAction;

    protected string $importClass = DefaultImport::class;
}
