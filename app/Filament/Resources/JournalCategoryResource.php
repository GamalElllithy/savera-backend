<?php

namespace App\Filament\Resources;

use App\Filament\Resources\JournalCategoryResource\Pages;
use App\Models\JournalCategory;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Journal categories admin (commerce slice). Admin-only writes; the
 * public API shows active categories only. Nothing is seeded — the
 * owner creates real editorial categories here.
 */
class JournalCategoryResource extends Resource
{
    protected static ?string $model = JournalCategory::class;

    protected static ?string $navigationIcon = 'heroicon-o-folder-open';

    protected static ?string $navigationLabel = 'تصنيفات الجورنال';

    protected static ?string $modelLabel = 'تصنيف جورنال';

    protected static ?string $pluralModelLabel = 'تصنيفات الجورنال';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('slug')->label('الرابط (slug)')->required()
                ->unique(ignoreRecord: true)
                ->helperText('حروف إنجليزية صغيرة وأرقام وشرطات بس.'),
            Forms\Components\TextInput::make('name_ar')->label('الاسم بالعربي')->required(),
            Forms\Components\TextInput::make('name_en')->label('الاسم بالإنجليزي'),
            Forms\Components\Textarea::make('description_ar')->label('الوصف بالعربي')->rows(3),
            Forms\Components\Textarea::make('description_en')->label('الوصف بالإنجليزي')->rows(3),
            Forms\Components\Select::make('status')->label('الحالة')->required()
                ->options(['draft' => 'مسودة', 'active' => 'نشط', 'disabled' => 'معطّل'])
                ->helperText('النشط بس هو اللي بيظهر في الموقع.'),
            Forms\Components\TextInput::make('sort_order')->label('ترتيب العرض')->numeric()->default(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name_ar')->label('الاسم')->searchable(),
            Tables\Columns\TextColumn::make('slug')->label('الرابط'),
            Tables\Columns\TextColumn::make('status')->label('الحالة')->badge(),
            Tables\Columns\TextColumn::make('sort_order')->label('الترتيب'),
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

        return $user !== null && (new SaveraAdminPolicy())->manageJournal($user);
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
            'index' => Pages\ListJournalCategories::route('/'),
            'create' => Pages\CreateJournalCategory::route('/create'),
            'edit' => Pages\EditJournalCategory::route('/{record}/edit'),
        ];
    }
}
