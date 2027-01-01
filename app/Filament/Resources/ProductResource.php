<?php

namespace App\Filament\Resources;

use App\Enums\FragranceFamily;
use App\Enums\Intensity;
use App\Enums\Occasion;
use App\Filament\Resources\ProductResource\Pages;
use App\Models\Product;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Filament admin (spec §7). Written against the Filament v3 resource API;
 * pin the exact Filament version after its licence/compatibility check
 * (spec §0.6) and adjust if v4 is chosen. Not run in this environment.
 * Variants are managed from the product edit page relation manager in the
 * host app; variant price is a required field with NO default value.
 */
class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('slug')->required()->unique(ignoreRecord: true),
            Forms\Components\TextInput::make('name_ar')->required(),
            Forms\Components\TextInput::make('name_en'),
            Forms\Components\Textarea::make('description_ar'),
            Forms\Components\Textarea::make('description_en'),
            Forms\Components\Select::make('status')
                ->options(['active' => 'نشط', 'disabled' => 'معطّل', 'draft' => 'مسودة'])
                ->required(),
            // Finder fields (Scent Worlds + Finder v1 section 6). All
            // optional: leaving one empty keeps it "not recorded yet"
            // (null) instead of forcing the owner to guess.
            // ALL THREE are internal pending data only for v1
            // (fragrance_family Brand seq 906; intensity and
            // occasion_tags by the same rule, Brand seq 916):
            // recording them here publishes nothing — no customer
            // payload, filter, facet, or navigation reads them until
            // values are confirmed from a real source.
            // Options come from the enums,
            // so the form can only offer recorded vocabulary values;
            // ProductFinderFieldsRequest carries the same vocabulary as
            // validation rules for the PHASE 08 admin, and the model
            // enum casts reject any other stored value.
            // formatStateUsing unwraps the model enum casts to the
            // string keys the options use.
            Forms\Components\Select::make('fragrance_family')
                ->label('عائلة العطر')
                ->helperText('داخلي فقط — قيد التأكيد، ومش بيظهر للعميل ولا بيشتغل كفلتر في v1. سيبه فاضي لو لسه مش متأكد.')
                ->options(FragranceFamily::optionsAr())
                ->placeholder('قيد التسجيل — لم يُحدد بعد')
                ->formatStateUsing(fn ($state) => $state instanceof FragranceFamily ? $state->value : $state),
            Forms\Components\Select::make('intensity')
                ->label('قوة العطر')
                ->helperText('داخلي فقط — قيد التأكيد، ومش بيظهر للعميل ولا بيشتغل كفلتر في v1. سيبه فاضي لو لسه مش متأكد.')
                ->options(Intensity::optionsAr())
                ->placeholder('قيد التسجيل — لم يُحدد بعد')
                ->formatStateUsing(fn ($state) => $state instanceof Intensity ? $state->value : $state),
            Forms\Components\Select::make('occasion_tags')
                ->label('يناسب إمتى؟')
                ->helperText('داخلي فقط — قيد التأكيد، ومش بيظهر للعميل ولا بيشتغل كفلتر في v1. سيبه فاضي لو لسه مش متأكد.')
                ->options(Occasion::optionsAr())
                ->multiple()
                ->placeholder('قيد التسجيل — لم يُحدد بعد')
                // Empty selection = cleared back to "not recorded"
                // (null), keeping [] for "recorded as no tags" only
                // when set deliberately through the API/request path.
                ->dehydrateStateUsing(fn ($state) => empty($state) ? null : array_values($state)),
            Forms\Components\TextInput::make('seo_title'),
            Forms\Components\Textarea::make('seo_description'),
            Forms\Components\TextInput::make('sort_order')->numeric()->default(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name_ar')->searchable(),
            Tables\Columns\TextColumn::make('slug'),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('fragrance_family')
                ->label('عائلة العطر')
                ->badge()
                ->formatStateUsing(fn ($state) => $state instanceof FragranceFamily ? $state->labelAr() : $state)
                ->placeholder('قيد التسجيل')
                ->toggleable(),
            Tables\Columns\TextColumn::make('intensity')
                ->label('قوة العطر')
                ->badge()
                ->formatStateUsing(fn ($state) => $state instanceof Intensity ? $state->labelAr() : $state)
                ->placeholder('قيد التسجيل')
                ->toggleable(),
            Tables\Columns\TextColumn::make('variants_count')->counts('variants'),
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

        return $user !== null && (new SaveraAdminPolicy())->changePrices($user);
    }

    public static function canEdit($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->changePrices($user);
    }

    public static function canDelete($record): bool
    {
        return false; // disable, never delete (spec §1.1)
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
