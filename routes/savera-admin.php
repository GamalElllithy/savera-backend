<?php
use App\Http\Controllers\Admin\{CustomerController,DashboardController,LocaleController,LoginController,MessageController,OfferController,OrderController,ProductController,SettingController};
use Illuminate\Support\Facades\Route;
/* SAVERA admin. Require from routes/web.php: require __DIR__.'/savera-admin.php';
   Every route except login (incl. POST /locale) is behind savera.admin
   (admin|staff; EnsureSaveraAdmin redirects guests to admin.login and 403s
   customers — plain 'auth' would 500 on the missing route('login')). Without the require, all admin
   routes 404 — a wiring failure, not a code failure. */
Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/login',[LoginController::class,'create'])->name('login');
        Route::post('/login',[LoginController::class,'store'])->middleware('throttle:10,1');
    });
    Route::middleware('savera.admin')->group(function () {
        Route::post('/locale',[LocaleController::class,'update'])->name('locale');
        Route::post('/logout',[LoginController::class,'destroy'])->name('logout');
        Route::get('/',[DashboardController::class,'index'])->name('dashboard');
        Route::resource('products',ProductController::class)->except('show');
        Route::resource('offers',OfferController::class)->except('show');
        Route::post('offers/preview',[OfferController::class,'preview'])->name('offers.preview');
        Route::get('orders',[OrderController::class,'index'])->name('orders.index');
        Route::get('orders/{order}',[OrderController::class,'show'])->name('orders.show');
        Route::patch('orders/{order}/status',[OrderController::class,'updateStatus'])->name('orders.status');
        Route::get('messages',[MessageController::class,'index'])->name('messages.index');
        Route::patch('messages/{message}/read',[MessageController::class,'markRead'])->name('messages.read');
        Route::get('customers',[CustomerController::class,'index'])->name('customers.index');
        Route::get('settings',[SettingController::class,'index'])->name('settings.index');
        Route::put('settings',[SettingController::class,'update'])->name('settings.update');
        Route::post('settings/image-rights',[SettingController::class,'storeImageRight'])->name('settings.image-rights.store');
        Route::delete('settings/image-rights/{right}',[SettingController::class,'destroyImageRight'])->name('settings.image-rights.destroy');
    });
});
