<?php

declare(strict_types=1);

namespace App\Filament\Resources\PackageChangeResource\Pages;

use App\Filament\Resources\PackageChangeResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewPackageChange extends ViewRecord
{
    protected static string $resource = PackageChangeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('edit')
                ->label('Edit')
                ->icon('heroicon-o-pencil')
                ->url(fn (): string => static::getUrl(['edit'])),

            Actions\Action::make('delete')
                ->label('Delete')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->confirm('Are you sure?'),
        ];
    }
}
