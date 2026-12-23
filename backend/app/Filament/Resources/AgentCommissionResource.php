<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\AgentCommissionResource\Pages;
use App\Models\AgentCommission;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class AgentCommissionResource extends Resource
{
    protected static ?string $model = AgentCommission::class;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', AgentCommission::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', AgentCommission::class);
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return Gate::allows('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return Gate::allows('deleteAny', AgentCommission::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('agent_id')
                    ->label('Agent')
                    ->relationship('agent', 'name')
                    ->searchable()
                    ->placeholder('Select Agent')
                    ->required(),

                Select::make('commission_type')
                    ->label('Commission Type')
                    ->required()
                    ->options([
                        'percentage' => 'Percentage',
                        'fixed' => 'Fixed Amount',
                    ]),

                TextInput::make('percentage')
                    ->label('Percentage (%)')
                    ->numeric()
                    ->step(0.01)
                    ->default(0.00)
                    ->reactive()
                    ->visible(function (array $context): bool {
                        return $context['data']['commission_type'] === 'percentage';
                    }),

                TextInput::make('fixed_amount')
                    ->label('Fixed Amount (BDT)')
                    ->numeric()
                    ->step(0.01)
                    ->default(0.00)
                    ->reactive()
                    ->visible(function (array $context): bool {
                        return $context['data']['commission_type'] === 'fixed';
                    }),

                TextInput::make('min_amount_bdt')
                    ->label('Minimum Amount (BDT)')
                    ->numeric()
                    ->step(0.01)
                    ->default(0.00),

                TextInput::make('max_amount_bdt')
                    ->label('Maximum Amount (BDT)')
                    ->numeric()
                    ->step(0.01)
                    ->default(0.00),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('agent.name')
                    ->label('Agent')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('commission_type')
                    ->label('Commission Type')
                    ->sortable(),

                TextColumn::make('percentage')
                    ->label('Percentage')
                    ->numeric()
                    ->suffix('%')
                    ->sortable(),

                TextColumn::make('fixed_amount')
                    ->label('Fixed Amount')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('min_amount_bdt')
                    ->label('Min Amount')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('max_amount_bdt')
                    ->label('Max Amount')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('commission_type')
                    ->label('Commission Type')
                    ->options([
                        'percentage' => 'Percentage',
                        'fixed' => 'Fixed Amount',
                    ]),
            ])
            ->actions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAgentCommissions::route('/'),
            'create' => Pages\CreateAgentCommission::route('/create'),
        ];
    }

    /**
     * @return Builder<AgentCommission>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN) {
            return $query;
        }

        $tenantId = auth()->user()?->tenant_id;
        if ($tenantId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('agent.employee.user', fn (Builder $q) => $q->where('tenant_id', $tenantId));
    }
}
