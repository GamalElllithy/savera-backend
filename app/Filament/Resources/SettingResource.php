<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SettingResource\Pages;
use App\Models\Setting;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class SettingResource extends Resource
{
    protected static ?string $model = Setting::class;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('key')->required()->disabled(fn ($record) => $record !== null),
            Forms\Components\KeyValue::make('value')
                ->helperText('القيمة تحت مفتاح value. الناقص من العميل يفضل فاضي ومُعلّم.'),
            Forms\Components\Toggle::make('is_missing_client_input')->disabled()
                ->helperText('شارة «ناقص من العميل» — ما بتتخفاش.'),

        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('key')->searchable(),
            Tables\Columns\TextColumn::make('is_missing_client_input')->boolean()
                ->label('ناقص من العميل'),
            Tables\Columns\TextColumn::make('updated_at')->dateTime(),

        ])->actions([Tables\Actions\EditAction::make()]);
    }


    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageSettings($user);
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageSettings($user);
    }

    public static function canEdit($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->manageSettings($user);
    }

    public static function canDelete($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->delete($user);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSettings::route('/'),
            'create' => Pages\CreateSetting::route('/create'),
            'edit' => Pages\EditSetting::route('/{record}/edit'),
        ];
    }
}
