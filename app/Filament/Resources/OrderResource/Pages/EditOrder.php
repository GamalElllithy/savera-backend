<?php
namespace App\Filament\Resources\OrderResource\Pages;
use App\Filament\Resources\OrderResource;
use App\Services\OrderStateMachine;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    /** Status changes go through the state machine, never a raw update. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $newStatus = $data['status'] ?? $record->status;
        unset($data['status']);
        if ($data !== []) {
            $record->update($data);
        }
        if ($newStatus !== $record->status) {
            app(OrderStateMachine::class)->transition($record, $newStatus, Auth::id());
        }

        return $record->fresh();
    }
}
