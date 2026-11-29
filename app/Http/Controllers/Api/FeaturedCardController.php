<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Card;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeaturedCardController extends Controller
{
    /* =====================================
       Kiemelt paklik lekérdezése
       ===================================== */

    public function index(): JsonResponse
    {
        $cards = Card::query()
            ->whereNotNull('featured_order')
            ->orderBy('featured_order')
            ->get();

        return response()->json($cards);
    }

    /* =====================================
       Kiemelt paklik módosítása
       ===================================== */

    public function update(
        Request $request
    ): JsonResponse {

        $validated = $request->validate([
            'card_ids' => [
                'required',
                'array',
                'size:3',
            ],

            'card_ids.*' => [
                'required',
                'string',
                'max:255',
                'distinct',
                'exists:cards,card_id',
            ],
        ], [
            'card_ids.required' =>
                'Válassz ki három paklit.',

            'card_ids.size' =>
                'Pontosan három paklit kell kiválasztani.',

            'card_ids.*.distinct' =>
                'Egy pakli csak egyszer választható ki.',

            'card_ids.*.exists' =>
                'A kiválasztott pakli nem található.',
        ]);

        $cardIds = array_values(
            $validated['card_ids']
        );

        $featuredCards = DB::transaction(
            function () use ($cardIds) {

                // A kiválasztott paklik ellenőrzése

                $selectedCards = Card::query()
                    ->whereIn('card_id', $cardIds)
                    ->orderBy('card_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('card_id');

                foreach ($cardIds as $cardId) {

                    if (!$selectedCards->has($cardId)) {
                        throw ValidationException::withMessages([
                            'card_ids' => [
                                'Az egyik kiválasztott pakli már nem található.',
                            ],
                        ]);
                    }
                }

                // Korábbi kiemelések eltávolítása

                Card::query()
                    ->whereNotNull('featured_order')
                    ->update([
                        'featured_order' => null,
                    ]);

                // Új kiemelések mentése

                foreach ($cardIds as $index => $cardId) {

                    Card::query()
                        ->whereKey($cardId)
                        ->update([
                            'featured_order' => $index + 1,
                        ]);
                }

                // Frissített kiemelt paklik

                return Card::query()
                    ->whereNotNull('featured_order')
                    ->orderBy('featured_order')
                    ->get();
            },
            3
        );

        return response()->json([
            'message' =>
                'A kiemelt paklik sikeresen módosítva.',

            'data' => $featuredCards,
        ]);
    }
}
