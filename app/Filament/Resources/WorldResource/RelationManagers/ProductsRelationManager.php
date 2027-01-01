<?php

namespace App\Filament\Resources\WorldResource\RelationManagers;

use App\Policies\SaveraAdminPolicy;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Manual curation of a world's products (Brand seq 901). Attach/detach
 * only — products themselves are never created or edited from here, and
 * assignment is never derived from fragrance_family or any other field.
 * Curated order is the pivot sort_order set at attach time (lower
 * first); re-ordering an attached product is detach + re-attach with the
 * new value in this slice (no drag-reorder claim — defined, not run).
 *
 * Detaching the last active product from a published world does not
 * change its status, but the public listing hides it immediately
 * (World::scopePubliclyVisible re-checks non-emptiness on read).
 */
class ProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'products';

    protected static ?string $title = 'المنتجات المرتّبة يدويًا';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name_ar')
            ->columns([
                Tables\Columns\TextColumn::make('pivot.sort_order')
                    ->label('ترتيب العرض في العالم'),
                Tables\Columns\TextColumn::make('name_ar')->label('المنتج')->searchable(),
                Tables\Columns\TextColumn::make('slug')->label('الرابط'),
                Tables\Columns\TextColumn::make('status')->label('حالة المنتج')->badge(),
            ])
            ->headerActions([
                Tables\Actions\AttachAction::make()
                    ->label('إضافة منتج للعالم')
                    ->form(fn (Tables\Actions\AttachAction $action): array => [
                        $action->getRecordSelect(),
                        Forms\Components\TextInput::make('sort_order')
                            ->label('ترتيب العرض في العالم (الأصغر الأول)')
                            ->numeric()->default(0)->required(),
                    ]),
            ])
            ->actions([
                Tables\Actions\DetachAction::make()->label('إزالة من العالم'),
            ]);
        // Row order comes from World::products() (pivot sort_order,
        // then product sort_order/id) — the same curated order the
        // public API serves.
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Auth::user();

        return $user !== null && (new SaveraAdminPolicy())->viewAny($user);
    }

    public function isReadOnly(): bool
    {
        $user = Auth::user();

        return $user === null || ! (new SaveraAdminPolicy())->manageWorlds($user);
    }
}
