<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CouponResource\Pages;
use App\Models\Coupon;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class CouponResource extends Resource
{
    protected static ?string $model = Coupon::class;

    protected static ?string $navigationIcon = 'heroicon-o-ticket';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')->required()->unique(ignoreRecord: true)
                ->helperText('بيتخزن uppercase والمقارنة مش حساسة لحالة الحروف.'),
            Forms\Components\Select::make('type')->required()
                ->options(['percentage' => 'نسبة', 'fixed_amount' => 'مبلغ ثابت']),
            Forms\Components\TextInput::make('value')->numeric()->required(),
            Forms\Components\TextInput::make('min_subtotal')->numeric(),
            Forms\Components\TextInput::make('max_discount')->numeric(),
            Forms\Components\DateTimePicker::make('starts_at'),
            Forms\Components\DateTimePicker::make('ends_at'),
            Forms\Components\TextInput::make('usage_limit')->numeric(),
            Forms\Components\TextInput::make('per_customer_limit')->numeric(),
            Forms\Components\Toggle::make('stackable_with_coupons'),
            Forms\Components\Select::make('status')
                ->options(['active' => 'نشط', 'disabled' => 'معطّل'])->required(),

        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('code')->searchable(),
            Tables\Columns\TextColumn::make('type'),
            Tables\Columns\TextColumn::make('value'),
            Tables\Columns\TextColumn::make('usage_count'),
            Tables\Columns\TextColumn::make('ends_at')->dateTime(),
            Tables\Columns\TextColumn::make('status')->badge(),

        ])->actions([Tables\Actions\EditAction::make()]);
    }


    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageOffersAndCoupons($user);
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageOffersAndCoupons($user);
    }

    public static function canEdit($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageOffersAndCoupons($user);
    }

    public static function canDelete($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->delete($user);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCoupons::route('/'),
            'create' => Pages\CreateCoupon::route('/create'),
            'edit' => Pages\EditCoupon::route('/{record}/edit'),
        ];
    }
}
