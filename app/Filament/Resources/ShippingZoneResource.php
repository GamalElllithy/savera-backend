<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShippingZoneResource\Pages;
use App\Models\ShippingZone;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Shipping zones admin (commerce slice). Zones/rates are money
 * configuration: admin-only writes. Tables ship empty — shipping stays
 * «يتحدد بعد التأكيد» until the owner records real zones and rates.
 */
class ShippingZoneResource extends Resource
{
    protected static ?string $model = ShippingZone::class;

    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?string $navigationLabel = 'مناطق الشحن';

    protected static ?string $modelLabel = 'منطقة شحن';

    protected static ?string $pluralModelLabel = 'مناطق الشحن';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name_ar')->label('اسم المنطقة بالعربي')->required(),
            Forms\Components\TextInput::make('name_en')->label('اسم المنطقة بالإنجليزي'),
            Forms\Components\TagsInput::make('governorates')->label('المحافظات')
                ->helperText('اسم كل محافظة زي ما العميل بيكتبها في الطلب بالظبط.'),
            Forms\Components\Select::make('status')->label('الحالة')->required()
                ->options(['disabled' => 'معطّلة', 'active' => 'نشطة', 'draft' => 'مسودة'])
                ->helperText('النشطة بس هي اللي بتتحسب في الشحن.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name_ar')->label('المنطقة')->searchable(),
            Tables\Columns\TextColumn::make('status')->label('الحالة')->badge(),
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
            'index' => Pages\ListShippingZones::route('/'),
            'create' => Pages\CreateShippingZone::route('/create'),
            'edit' => Pages\EditShippingZone::route('/{record}/edit'),
        ];
    }
}
