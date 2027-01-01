<?php

namespace App\Filament\Resources;

use App\Filament\Resources\WorldResource\Pages;
use App\Filament\Resources\WorldResource\RelationManagers\ProductsRelationManager;
use App\Models\World;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Unique;

/**
 * Worlds admin (Brand seq 901). Editorial discovery, managed separately
 * from collections (commercial grouping/offers). Admin-only writes; the
 * public API shows published + hero-documented + non-empty worlds only
 * (World::scopePubliclyVisible). Nothing is seeded and no product is
 * pre-assigned — the owner creates real worlds and curates products into
 * them by hand (ProductsRelationManager, manual pivot order).
 *
 * Publishing is gated: an empty world, one missing either title (EN
 * and AR both mandatory), one whose hero image source/licence is
 * undocumented, or one missing hero alt text in either language
 * cannot be published. The form requires those fields when
 * status=published, the create/edit pages refuse the transition with
 * a readable error, and the model hook is the final enforcement for
 * every writer. The table's "visible to public now" column is
 * computed in the table query itself
 * (World::scopeWithVisibleToPublicNow(), which reuses
 * scopePubliclyVisible() verbatim as a subquery — same semantics, no
 * drift, no query per row), so a published world that auto-hides is
 * visible to the editor, not silent. Hero alt text is capped at 200
 * chars per language here and in WorldRequest (seq 921).
 */
class WorldResource extends Resource
{
    protected static ?string $model = World::class;

    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationLabel = 'العوالم';

    protected static ?string $modelLabel = 'عالم';

    protected static ?string $pluralModelLabel = 'العوالم';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('slug')->label('الرابط (slug)')->required()
                // Unique among active worlds only — a soft-deleted
                // world's slug may be reused (unique slug_active).
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->whereNull('deleted_at'))
                ->helperText('حروف إنجليزية صغيرة وأرقام وشرطات بس.'),
            Forms\Components\TextInput::make('title_ar')->label('العنوان بالعربي')->required(),
            Forms\Components\TextInput::make('title_en')->label('العنوان بالإنجليزي')
                ->required(fn (Forms\Get $get): bool => $get('status') === 'published')
                ->helperText('العنوانين (عربي وإنجليزي) مطلوبين للنشر.'),
            Forms\Components\Textarea::make('description_ar')->label('الوصف التحريري بالعربي')->rows(4),
            Forms\Components\Textarea::make('description_en')->label('الوصف التحريري بالإنجليزي')->rows(4),
            Forms\Components\TextInput::make('hero_image_url')->label('رابط صورة الغلاف (hero)')
                ->url()->maxLength(2048)
                ->required(fn (Forms\Get $get): bool => $get('status') === 'published')
                ->helperText('مطلوبة للنشر، مع مصدرها وترخيصها.'),
            Forms\Components\TextInput::make('hero_image_source')->label('مصدر صورة الغلاف')
                ->maxLength(500)
                ->required(fn (Forms\Get $get): bool => $get('status') === 'published')
                ->helperText('الصورة جت منين: مصوّر، وكالة، تصوير العميل... من غير مصدر موثّق العالم ما يتنشرش.'),
            Forms\Components\TextInput::make('hero_image_licence')->label('ترخيص صورة الغلاف')
                ->maxLength(500)
                ->required(fn (Forms\Get $get): bool => $get('status') === 'published')
                ->helperText('الترخيص أو الإذن اللي بيغطي الاستخدام ده، وأي سطر ائتمان مطلوب.'),
            Forms\Components\TextInput::make('hero_image_alt_ar')->label('النص البديل لصورة الغلاف بالعربي (alt)')
                ->maxLength(200)
                ->required(fn (Forms\Get $get): bool => $get('status') === 'published')
                ->helperText('مطلوب للنشر بالعربي والإنجليزي. حد أقصى 200 حرف.'),
            Forms\Components\TextInput::make('hero_image_alt_en')->label('النص البديل لصورة الغلاف بالإنجليزي (alt)')
                ->maxLength(200)
                ->required(fn (Forms\Get $get): bool => $get('status') === 'published')
                ->helperText('مطلوب للنشر بالعربي والإنجليزي. حد أقصى 200 حرف.'),
            Forms\Components\Select::make('status')->label('الحالة')->required()
                ->options(['draft' => 'مسودة', 'published' => 'منشور'])
                ->default('draft')
                ->helperText('المنشور بيظهر في الموقع بس لو صورة الغلاف موثّقة وفيه منتجات نشطة مرتّبة يدويًا. العالم الفاضي أو غير الموثّق ما يتنشرش.'),
            Forms\Components\TextInput::make('sort_order')->label('ترتيب العرض')->numeric()->default(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // visible_to_public_now is selected by the table query
            // itself (subquery reusing publiclyVisible() verbatim);
            // the column below only reads that attribute — never a
            // query per row.
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query->withVisibleToPublicNow()
            )
            ->columns([
                Tables\Columns\TextColumn::make('title_ar')->label('العنوان')->searchable(),
                Tables\Columns\TextColumn::make('slug')->label('الرابط'),
                Tables\Columns\TextColumn::make('status')->label('الحالة')->badge(),
                Tables\Columns\TextColumn::make('active_products_count')
                    ->label('منتجات نشطة')
                    ->counts('activeProducts'),
                Tables\Columns\IconColumn::make('hero_image_source')
                    ->label('صورة موثّقة')
                    ->boolean()
                    ->getStateUsing(fn (World $record): bool => $record->hasDocumentedHeroImage()),
                // Selected by withVisibleToPublicNow() in the table query
                // above (same publiclyVisible() scope as the public API):
                // a published world that auto-hides shows as not visible
                // here instead of hiding silently. No per-row query.
                Tables\Columns\IconColumn::make('visible_to_public_now')
                    ->label('ظاهر للجمهور الآن')
                    ->boolean()
                    ->getStateUsing(fn (World $record): bool => (bool) $record->visible_to_public_now),
                Tables\Columns\TextColumn::make('sort_order')->label('الترتيب'),
            ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [
            ProductsRelationManager::class,
        ];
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

        return $user !== null && (new SaveraAdminPolicy())->manageWorlds($user);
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
            'index' => Pages\ListWorlds::route('/'),
            'create' => Pages\CreateWorld::route('/create'),
            'edit' => Pages\EditWorld::route('/{record}/edit'),
        ];
    }
}
