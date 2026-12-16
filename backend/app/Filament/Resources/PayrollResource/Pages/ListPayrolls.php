<?php

namespace App\Filament\Resources\PayrollResource\Pages;

use App\Filament\Resources\PayrollResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListPayrolls extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.payroll-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "Payrolls";
    protected static ?string \$title = "Payrolls";

    protected function getTableQuery()
    {
        return Payroll::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
