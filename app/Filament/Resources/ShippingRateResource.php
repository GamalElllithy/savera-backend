<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShippingRateResource\Pages;
use App\Models\ShippingRate;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Shipping rates admin (commerce slice). Admin-only; amounts are the
 * owner's real fees, recorded here — never seeded or suggested by code.
 */
class ShippingRateResource extends Resource
{
    protected static ?string $model = ShippingRate::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'أسعار الشحن';

    protected static ?string $modelLabel = 'سعر شحن';

    protected static ?string $pluralModelLabel = 'أسعار الشحن';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('zone_id')->label('المنطقة')->required()
                ->relationship('zone', 'name_ar')->searchable()->preload(),
            Forms\Components\TextInput::make('amount')->label('سعر الشحن')->numeric()->required(),
            Forms\Components\TextInput::make('free_over_amount')->label('شحن مجاني فوق مبلغ')
                ->numeric()
                ->helperText('سيبه فاضي لو مافيش شحن مجاني.'),
            Forms\Components\DateTimePicker::make('starts_at')->label('يبدأ من'),
            Forms\Components\DateTimePicker::make('ends_at')->label('ينتهي في'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('zone.name_ar')->label('المنطقة'),
            Tables\Columns\TextColumn::make('amount')->label('السعر'),
            Tables\Columns\TextColumn::make('free_over_amount')->label('مجاني فوق'),
            Tables\Columns\TextColumn::make('starts_at')->label('من')->dateTime(),
            Tables\Columns\TextColumn::make('ends_at')->label('إلى')->dateTime(),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->viewAny($user);
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageShipping($user);
    }

    public static function canEdit($record): bool
    {
        return static::canCreate();
    }

    public static function canDelete($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->delete($user);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShippingRates::route('/'),
            'create' => Pages\CreateShippingRate::route('/create'),
            'edit' => Pages\EditShippingRate::route('/{record}/edit'),
        ];
    }
}
