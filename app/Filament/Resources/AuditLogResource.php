<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AuditLogResource\Pages;
use App\Policies\SaveraAdminPolicy;
use App\Models\AuditLog;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/** Read-only in admin (spec \u00a77). Corrections are new rows, never edits. */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-magnifying-glass';

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('action')->searchable(),
            Tables\Columns\TextColumn::make('actor_user_id'),
            Tables\Columns\TextColumn::make('subject_type'),
            Tables\Columns\TextColumn::make('subject_id'),
            Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
        ]);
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

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getPages(): array
    {
        return ['index' => Pages\ListAuditLogs::route('/')];
    }
}
