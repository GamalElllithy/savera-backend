<?php

namespace App\Filament\Resources;

use App\Filament\Resources\JournalArticleResource\Pages;
use App\Models\JournalArticle;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Journal articles admin (commerce slice). Admin-only writes; drafts
 * and future-scheduled articles never reach the public API. Cover
 * images are URLs the owner supplies — no stock/AI image is presented
 * as editorial photography by this code.
 */
class JournalArticleResource extends Resource
{
    protected static ?string $model = JournalArticle::class;

    protected static ?string $navigationIcon = 'heroicon-o-newspaper';

    protected static ?string $navigationLabel = 'مقالات الجورنال';

    protected static ?string $modelLabel = 'مقال';

    protected static ?string $pluralModelLabel = 'مقالات الجورنال';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('category_id')->label('التصنيف')
                ->relationship('category', 'name_ar')->searchable()->preload(),
            Forms\Components\TextInput::make('slug')->label('الرابط (slug)')->required()
                ->unique(ignoreRecord: true)
                ->helperText('حروف إنجليزية صغيرة وأرقام وشرطات بس.'),
            Forms\Components\TextInput::make('title_ar')->label('العنوان بالعربي')->required(),
            Forms\Components\TextInput::make('title_en')->label('العنوان بالإنجليزي'),
            Forms\Components\Textarea::make('excerpt_ar')->label('مختصر بالعربي')->rows(2),
            Forms\Components\Textarea::make('excerpt_en')->label('مختصر بالإنجليزي')->rows(2),
            Forms\Components\Textarea::make('body_ar')->label('المحتوى بالعربي')->rows(12),
            Forms\Components\Textarea::make('body_en')->label('المحتوى بالإنجليزي')->rows(12),
            Forms\Components\TextInput::make('cover_image_url')->label('رابط صورة الغلاف')->url(),
            Forms\Components\Select::make('status')->label('الحالة')->required()
                ->options(['draft' => 'مسودة', 'published' => 'منشور', 'archived' => 'مؤرشف'])
                ->helperText('المنشور بس هو اللي بيظهر في الموقع.'),
            Forms\Components\DateTimePicker::make('published_at')->label('تاريخ النشر')
                ->helperText('تاريخ في المستقبل = المقال مجدول ومش هيظهر قبل ميعاده.'),
            Forms\Components\Toggle::make('featured')->label('مميز'),
            Forms\Components\TextInput::make('seo_title')->label('عنوان SEO'),
            Forms\Components\Textarea::make('seo_description')->label('وصف SEO')->rows(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('title_ar')->label('العنوان')->searchable(),
            Tables\Columns\TextColumn::make('category.name_ar')->label('التصنيف'),
            Tables\Columns\TextColumn::make('status')->label('الحالة')->badge(),
            Tables\Columns\TextColumn::make('published_at')->label('النشر')->dateTime(),
            Tables\Columns\IconColumn::make('featured')->label('مميز')->boolean(),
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
            'index' => Pages\ListJournalArticles::route('/'),
            'create' => Pages\CreateJournalArticle::route('/create'),
            'edit' => Pages\EditJournalArticle::route('/{record}/edit'),
        ];
    }
}
