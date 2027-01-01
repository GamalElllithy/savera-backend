<?php
namespace App\Services;
use App\Models\{ContactMessage,Order,Product,ProductVariant};
/** Every number queried live; empty DB => zeros/empty, never decorated. */
class DashboardStats {
    public function all(): array {
        $today=now('Africa/Cairo')->startOfDay();
        $series=[];
        for($i=29;$i>=0;$i--){ $day=now('Africa/Cairo')->subDays($i)->startOfDay();
            $series[]=['date'=>$day->toDateString(),'total'=>(string)Order::query()
                ->where('status','!=','cancelled')->whereBetween('created_at',[$day,$day->copy()->endOfDay()])
                ->sum('grand_total')]; }
        return [
            'products'=>Product::query()->count(),
            'orders'=>Order::query()->count(),
            // Revenue definition: grand_total of non-cancelled orders.
            'revenue'=>(string)Order::query()->where('status','!=','cancelled')->sum('grand_total'),
            'unread_messages'=>ContactMessage::query()->whereNull('read_at')->count(),
            'new_orders_today'=>Order::query()->where('status','!=','cancelled')->where('created_at','>=',$today)->count(),
            'low_stock'=>ProductVariant::query()->whereHas('product',fn($q)=>$q->where('status','active'))
                ->whereNotNull('low_stock_threshold')
                ->whereColumn('stock_quantity','<=','low_stock_threshold')->count(),
            'last_orders'=>Order::query()->latest()->limit(5)->get(),
            'sales_30d'=>$series,
        ];
    }
}
