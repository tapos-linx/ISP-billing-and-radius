<?php

namespace App\Filament\Resources\AttendanceResource\Pages;

use App\Filament\Resources\AttendanceResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListAttendances extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.attendance-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "Attendances";
    protected static ?string \$title = "Attendances";

    protected function getTableQuery()
    {
        return Attendance::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
