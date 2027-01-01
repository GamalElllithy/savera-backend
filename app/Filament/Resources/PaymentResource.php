<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PaymentResource\Pages;
use App\Models\Payment;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Payments admin (commerce slice): READ-ONLY list. Status changes go
 * through the audited admin endpoint (PaymentService::transition) so
 * every change writes history + audit — this form must never become a
 * side door that edits status/amount directly.
 */
class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationLabel = 'المدفوعات';

    protected static ?string $modelLabel = 'دفعة';

    protected static ?string $pluralModelLabel = 'المدفوعات';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('method')->label('طريقة الدفع')->disabled(),
            Forms\Components\TextInput::make('status')->label('الحالة')->disabled(),
            Forms\Components\TextInput::make('amount')->label('المبلغ')->disabled(),
            Forms\Components\TextInput::make('currency')->label('العملة')->disabled(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('order.order_number')->label('رقم الطلب')->searchable(),
            Tables\Columns\TextColumn::make('method')->label('الطريقة'),
            Tables\Columns\TextColumn::make('status')->label('الحالة')->badge(),
            Tables\Columns\TextColumn::make('amount')->label('المبلغ'),
            Tables\Columns\TextColumn::make('currency')->label('العملة'),
            Tables\Columns\TextColumn::make('paid_at')->label('اتدفع')->dateTime(),
            Tables\Columns\TextColumn::make('created_at')->label('اتعمل')->dateTime(),
        ]);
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
        return false;
    }

    public static function canEdit($record): bool
    {
        return false; // transitions only via the audited admin endpoint
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayments::route('/'),
        ];
    }
}
