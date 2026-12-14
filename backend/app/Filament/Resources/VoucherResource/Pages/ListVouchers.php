<?php

declare(strict_types=1);

namespace App\Filament\Resources\VoucherResource\Pages;

use App\Filament\Resources\VoucherResource;
use App\Models\HotspotVoucher;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListVouchers extends ListRecords
{
    protected static string $resource = VoucherResource::class;

    protected function getQuery(): Builder
    {
        $query = HotspotVoucher::query();

        if (method_exists($this->getResource(), 'getEloquentQuery')) {
            $query = $this->getResource()::getEloquentQuery()->getQuery();
        }

        return $query;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
