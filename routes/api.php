<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\CardController;
use App\Http\Controllers\Api\CardFilterController;
use App\Http\Controllers\Api\CardImageController;
use App\Http\Middleware\EnsureAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\FeaturedCardController;

/* =========================================
   Bejelentkezés és felhasználói adatok
   ========================================= */

Route::post('/login', [
    AuthenticatedSessionController::class,
    'store'
]);

Route::middleware('auth:sanctum')->group(function () {

    // Bejelentkezett felhasználó adatai

    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // Kijelentkezés

    Route::post('/logout', [
        AuthenticatedSessionController::class,
        'destroy'
    ]);

});

/* =========================================
   Nyilvános gyűjteményi útvonalak
   ========================================= */

// Teljes gyűjtemény

Route::get('/cards', [
    CardController::class,
    'index'
]);

// Eladó paklik

Route::get('/cards/for-sale', [
    CardController::class,
    'forSale'
]);

// Egy pakli részletes adatai

Route::get('/cards/{card_id}', [
    CardController::class,
    'show'
]);

// Gyűjtemény szűrése

Route::post('/cards/filter', CardFilterController::class);
// Főoldali kiemelt paklik

Route::get(
    '/featured-cards',
    [FeaturedCardController::class, 'index']
);

/* =========================================
   Adminisztrátori útvonalak
   ========================================= */

Route::middleware([
    'auth:sanctum',
    EnsureAdmin::class
])->group(function () {

    // Új pakli felvétele

    Route::post('/cards', [
        CardController::class,
        'store'
    ]);

    // Meglévő pakli módosítása

    Route::match(['put', 'patch'], '/cards/{card_id}', [
        CardController::class,
        'update'
    ]);

    // Pakli törlése

    Route::delete('/cards/{card_id}', [
        CardController::class,
        'destroy'
    ]);

    /* =====================================
       Fényképek kezelése
       ===================================== */

    // Fénykép feltöltése

    Route::post(
        '/cards/{card_id}/images',
        [CardImageController::class, 'store']
    );

    // Fénykép eltávolítása

    Route::delete(
        '/cards/{card_id}/images',
        [CardImageController::class, 'destroy']
    );

    // Borítókép kiválasztása

    Route::patch(
        '/cards/{card_id}/images/cover',
        [CardImageController::class, 'setCover']
    );

    Route::patch(
    '/cards/{card_id}/images/cover',
    [CardImageController::class, 'setCover']
);
// Kiemelt paklik módosítása

Route::put(
    '/featured-cards',
    [FeaturedCardController::class, 'update']
);

});
