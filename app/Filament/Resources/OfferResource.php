<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OfferResource\Pages;
use App\Models\Offer;
use App\Policies\SaveraAdminPolicy;
use App\Services\OfferEngine;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class OfferResource extends Resource
{
    protected static ?string $model = Offer::class;

    protected static ?string $navigationIcon = 'heroicon-o-tag';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')->required()->unique(ignoreRecord: true),
            Forms\Components\TextInput::make('name_ar')->required()
                ->helperText('الاسم ده بيظهر للعميل في ملخص الطلب.'),
            Forms\Components\TextInput::make('name_en'),
            Forms\Components\Select::make('type')->required()->options([
                'bundle_fixed_price' => 'باندل بسعر ثابت',
                'second_half_price' => 'الثاني بنصف السعر',
                'buy_x_get_y_free' => 'اشتري X والـY مجانًا',
                'percentage' => 'نسبة',
                'fixed_amount' => 'مبلغ ثابت',
            ]),
            Forms\Components\KeyValue::make('config')
                ->helperText('معاملات النوع. الأسعار كنص عشري، مثال bundle_price: "1000.00".'),
            Forms\Components\TextInput::make('priority')->numeric()->required()
                ->helperText('لازم تكون فريدة بين العروض النشطة المتعارضة.'),
            Forms\Components\Toggle::make('stackable'),
            Forms\Components\DateTimePicker::make('starts_at'),
            Forms\Components\DateTimePicker::make('ends_at'),
            Forms\Components\Select::make('status')
                ->options(['active' => 'نشط', 'disabled' => 'معطّل'])->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('code'),
            Tables\Columns\TextColumn::make('name_ar'),
            Tables\Columns\TextColumn::make('type'),
            Tables\Columns\TextColumn::make('priority')->sortable(),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('ends_at')->dateTime(),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    /** Priority-conflict guard runs before any save reaches the database. */
    public static function assertPriorityAllowed(array $data, ?Offer $record = null): void
    {
        if (($data['status'] ?? null) !== 'active') {
            return;
        }
        $candidate = new Offer($data);
        $candidate->id = $record?->id;
        $candidate->config = is_array($data['config'] ?? null) ? $data['config'] : [];
        OfferEngine::assertNoPriorityConflict(
            $candidate,
            Offer::query()->where('status', 'active')->get()
        );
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
            'index' => Pages\ListOffers::route('/'),
            'create' => Pages\CreateOffer::route('/create'),
            'edit' => Pages\EditOffer::route('/{record}/edit'),
        ];
    }
}
