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
            Actions\EditAction::make()
                ->label('Edit')
                ->icon('heroicon-o-pencil'),

            Actions\DeleteAction::make()
                ->label('Delete')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation(),
        ];
    }
}
