<?php

namespace App\Filament\Resources\LeaveResource\Pages;

use App\Filament\Resources\LeaveResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListLeaves extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.leave-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "Leaves";
    protected static ?string \$title = "Leaves";

    protected function getTableQuery()
    {
        return Leave::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
