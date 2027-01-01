<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OrderResource\Pages;
use App\Models\Order;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('order_number')->disabled(),
            Forms\Components\TextInput::make('customer_name')->disabled(),
            Forms\Components\TextInput::make('customer_phone')->disabled(),
            Forms\Components\Select::make('status')->required()->options([
                'pending_confirmation' => 'بانتظار التأكيد',
                'confirmed' => 'مؤكد',
                'preparing' => 'بيتجهز',
                'shipped' => 'اتشحن',
                'delivered' => 'اتسلّم',
                'cancelled' => 'ملغي',
            ])->helperText('الانتقالات المسموحة بس؛ الإلغاء بيرجّع المخزون.'),
            Forms\Components\TextInput::make('payment_status')->disabled(),
            Forms\Components\TextInput::make('subtotal')->disabled(),
            Forms\Components\TextInput::make('discount_total')->disabled(),
            Forms\Components\TextInput::make('tax_amount')->disabled(),
            Forms\Components\TextInput::make('shipping_amount')->disabled()
                ->helperText('فاضي = الشحن لسه ما اتحددش، مش صفر.'),
            Forms\Components\TextInput::make('grand_total')->disabled(),

        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('order_number')->searchable(),
            Tables\Columns\TextColumn::make('customer_name')->searchable(),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('payment_status')->badge(),
            Tables\Columns\TextColumn::make('grand_total'),
            Tables\Columns\TextColumn::make('placed_at')->dateTime()->sortable(),

        ])->actions([Tables\Actions\EditAction::make()]);
    }


    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageOrders($user);
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false; // orders are created by checkout only, never by hand
    }

    public static function canEdit($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageOrders($user);
    }

    public static function canDelete($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->delete($user);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'create' => Pages\CreateOrder::route('/create'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
