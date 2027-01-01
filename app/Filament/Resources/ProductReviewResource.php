<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductReviewResource\Pages;
use App\Models\ProductReview;
use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Review moderation queue (commerce slice). Reviews arrive from
 * customers only — canCreate is always false, so no review can be
 * fabricated from the admin. Customer copy is read-only here; the
 * admin decision is the status (+ optional internal note). Editing
 * status through this form is a convenience path; the audited path is
 * ReviewService::moderate via POST /admin/reviews/{id}/moderate.
 */
class ProductReviewResource extends Resource
{
    protected static ?string $model = ProductReview::class;

    protected static ?string $navigationIcon = 'heroicon-o-star';

    protected static ?string $navigationLabel = 'تقييمات المنتجات';

    protected static ?string $modelLabel = 'تقييم';

    protected static ?string $pluralModelLabel = 'تقييمات المنتجات';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('author_name')->label('اسم العميل')->disabled(),
            Forms\Components\TextInput::make('author_email')->label('إيميل العميل (للإدارة بس)')->disabled(),
            Forms\Components\TextInput::make('rating')->label('التقييم من 5')->disabled(),
            Forms\Components\Toggle::make('verified_purchase')->label('شراء موثّق')->disabled()
                ->helperText('بيتحدد تلقائيًا من دليل الطلب، مش بيتعدل يدويًا.'),
            Forms\Components\Textarea::make('body_ar')->label('نص التقييم (عربي)')->disabled()->rows(4),
            Forms\Components\Textarea::make('body_en')->label('نص التقييم (إنجليزي)')->disabled()->rows(4),
            Forms\Components\Select::make('status')->label('حالة المراجعة')->required()
                ->options(['pending' => 'قيد المراجعة', 'approved' => 'منشور', 'rejected' => 'مرفوض'])
                ->helperText('المنشور بس هو اللي بيظهر في صفحة المنتج.'),
            Forms\Components\Textarea::make('moderation_note')->label('ملحوظة داخلية')->rows(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('product.name_ar')->label('المنتج'),
            Tables\Columns\TextColumn::make('author_name')->label('العميل')->searchable(),
            Tables\Columns\TextColumn::make('rating')->label('التقييم'),
            Tables\Columns\IconColumn::make('verified_purchase')->label('موثّق')->boolean(),
            Tables\Columns\TextColumn::make('status')->label('الحالة')->badge(),
            Tables\Columns\TextColumn::make('created_at')->label('وصل')->dateTime(),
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
        return false; // reviews come from customers, never fabricated here
    }

    public static function canEdit($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->moderateReviews($user);
    }

    public static function canDelete($record): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->delete($user);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProductReviews::route('/'),
            'edit' => Pages\EditProductReview::route('/{record}/edit'),
        ];
    }
}
