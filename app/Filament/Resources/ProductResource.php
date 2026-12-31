<?php

namespace App\Filament\Resources;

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
            Tables\Columns\TextColumn::make('variants_count')->counts('variants'),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function canCreate(): bool
    {
        return (new SaveraAdminPolicy())->changePrices(Auth::user());
    }

    public static function canEdit($record): bool
    {
        return (new SaveraAdminPolicy())->changePrices(Auth::user());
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
