<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Card;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\CardImage;

class CardImageController extends Controller
{
    /* =====================================
       Fénykép feltöltése
       ===================================== */

    public function store(
        Request $request,
        string $card_id
    ): JsonResponse {

        // A pakli létezésének ellenőrzése

        Card::findOrFail($card_id);

        // Feltöltött fájl ellenőrzése

        $request->validate([
            'image' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:8192',
            ],
        ], [
            'image.required' =>
                'Válassz ki egy fényképet.',

            'image.image' =>
                'A feltöltött fájl nem érvényes kép.',

            'image.mimes' =>
                'Csak JPG, PNG és WEBP képek tölthetők fel.',

            'image.max' =>
                'A fénykép mérete legfeljebb 8 MB lehet.',
        ]);

        $file = $request->file('image');

        // Egyedi fájlnév létrehozása

        $filename = 'card-photo-'
            . Str::uuid()
            . '.'
            . $file->extension();

        $disk = Storage::disk('card_images');

        try {

            // Képfájl mentése

            $disk->putFileAs(
                '',
                $file,
                $filename
            );

            // Adatbázis módosítása

            $result = DB::transaction(
                function () use ($card_id, $filename) {

                    $card = Card::query()
                        ->lockForUpdate()
                        ->findOrFail($card_id);

                    // Következő sorrendi érték

                    $lastOrder = $card->images()
                        ->reorder()
                        ->max('sort_order');

                    $nextOrder = $lastOrder === null
                        ? 0
                        : (int) $lastOrder + 1;

                    // Képrekord létrehozása

                    $image = $card->images()->create([
                        'image_path' => $filename,
                        'alt_text' => null,
                        'caption' => null,
                        'sort_order' => $nextOrder,
                    ]);

                    // Automatikus borítókép

                    $cover = trim(
                        (string) $card->cover_image
                    );

                    if (
                        $cover === '' ||
                        strcasecmp($cover, 'card.jpg') === 0
                    ) {
                        $card->cover_image = $filename;
                        $card->save();
                    }

                    return [
                        'image' => $image,
                        'cover_image' => $card->cover_image,
                    ];
                }
            );

        } catch (\Throwable $exception) {

            // Sikertelen mentés esetén
            // az új képfájl eltávolítása

            try {
                $disk->delete($filename);
            } catch (\Throwable $cleanupException) {
                report($cleanupException);
            }

            throw $exception;
        }

        return response()->json([
            'message' => 'A fénykép sikeresen feltöltve.',
            'image' => $result['image'],
            'cover_image' => $result['cover_image'],
        ], 201);
    }

/* =====================================
   Fénykép eltávolítása
   ===================================== */

public function destroy(
    Request $request,
    string $card_id
): JsonResponse {

    $validated = $request->validate([
        'image_path' => [
            'required',
            'string',
            'max:255',
        ],
    ]);

    $path = $validated['image_path'];

    // A helyettesítő kép nem törölhető

    abort_if(
        strcasecmp($path, 'card.jpg') === 0,
        422,
        'A helyettesítő kép nem törölhető.'
    );

    $result = DB::transaction(
        function () use ($card_id, $path) {

            $card = Card::query()
                ->lockForUpdate()
                ->findOrFail($card_id);

            // Annak ellenőrzése, hogy a kép
            // valóban ehhez a paklihoz tartozik

            $isCover = trim(
                (string) $card->cover_image
            ) === $path;

            $matches = $card->images()
                ->get()
                ->filter(function ($image) use ($path) {
                    return trim(
                        (string) $image->image_path
                    ) === $path;
                });

            if (!$isCover && $matches->isEmpty()) {
                abort(
                    404,
                    'A fénykép nem található.'
                );
            }

            // Kapcsolódó képrekordok törlése

            if ($matches->isNotEmpty()) {
                $card->images()
                    ->reorder()
                    ->whereIn(
                        'id',
                        $matches->pluck('id')->all()
                    )
                    ->delete();
            }

            // Megmaradt fényképek lekérése

            $remainingImages = $card->images()->get();

            // Új borítókép beállítása, ha szükséges

            if ($isCover) {

                $nextImage = $remainingImages->first(
                    function ($image) {

                        $imagePath = trim(
                            (string) $image->image_path
                        );

                        return $imagePath !== ''
                            && strcasecmp(
                                $imagePath,
                                'card.jpg'
                            ) !== 0;
                    }
                );

                $card->cover_image = $nextImage
                    ? trim($nextImage->image_path)
                    : 'card.jpg';

                $card->save();
            }

            return [
                'cover_image' => $card->cover_image,
                'images' => $remainingImages,
            ];
        }
    );

    /* =====================================
       Fizikai képfájl biztonságos törlése
       ===================================== */

    $warning = null;

    // Csak az új feltöltőrendszer által
    // generált fájlneveket töröljük fizikailag

    $managedFile = preg_match(
        '/\Acard-photo-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(jpe?g|png|webp)\z/',
        $path
    ) === 1;

    if ($managedFile) {

        try {

            // Másik pakli borítóképeként szerepel?

            $usedAsCover = Card::query()
                ->whereRaw(
                    'LOWER(TRIM(cover_image)) = ?',
                    [strtolower($path)]
                )
                ->exists();

            // Másik képrekord használja?

            $usedAsImage = CardImage::query()
                ->whereRaw(
                    'LOWER(TRIM(image_path)) = ?',
                    [strtolower($path)]
                )
                ->exists();

            if (!$usedAsCover && !$usedAsImage) {

                $deleted = Storage::disk('card_images')
                    ->delete($path);

                if (!$deleted) {
                    $warning =
                        'A képfájl fizikai törlése nem sikerült.';
                }
            }

        } catch (\Throwable $exception) {

            report($exception);

            $warning =
                'A képfájl fizikai törlése nem sikerült.';
        }
    }

    return response()->json([
        'message' => 'A fénykép sikeresen eltávolítva.',
        'cover_image' => $result['cover_image'],
        'images' => $result['images'],
        'warning' => $warning,
    ]);
}


    /* =====================================
       Borítókép beállítása
       ===================================== */

    public function setCover(
        Request $request,
        string $card_id
    ): JsonResponse {

        $validated = $request->validate([
            'image_path' => [
                'required',
                'string',
                'max:255',
            ],
        ]);

        $path = trim($validated['image_path']);

        // Érvényes képelérési út ellenőrzése

        $validPath = static function (string $value): bool {
            return $value !== ''
                && strcasecmp($value, 'card.jpg') !== 0
                && !str_contains($value, '\\')
                && !str_contains($value, ':')
                && !str_contains($value, "\0")
                && array_intersect(
                    explode('/', $value),
                    ['', '.', '..']
                ) === [];
        };

        abort_unless(
            $validPath($path),
            422,
            'Érvénytelen fénykép.'
        );

        $result = DB::transaction(
            function () use ($card_id, $path, $validPath) {

                $card = Card::query()
                    ->lockForUpdate()
                    ->findOrFail($card_id);

                $oldCover = trim(
                    (string) $card->cover_image
                );

                $images = $card->images()->get();

                // Csak az adott paklihoz tartozó kép választható

                $belongsToCard =
                    $oldCover === $path ||
                    $images->contains(
                        fn ($image) =>
                            trim((string) $image->image_path) === $path
                    );

                abort_unless(
                    $belongsToCard,
                    404,
                    'A fénykép nem található.'
                );

                abort_unless(
                    Storage::disk('card_images')->exists($path),
                    422,
                    'A képfájl nem érhető el.'
                );

                if ($oldCover !== $path) {

                    // A régi, kizárólag borítóként tárolt
                    // fénykép megőrzése a galériában

                    if (
                        $validPath($oldCover) &&
                        !$images->contains(
                            fn ($image) =>
                                trim((string) $image->image_path) === $oldCover
                        )
                    ) {

                        $lastOrder = $images->max('sort_order');

                        $card->images()->create([
                            'image_path' => $oldCover,
                            'alt_text' => null,
                            'caption' => null,
                            'sort_order' => $lastOrder === null
                                ? 0
                                : (int) $lastOrder + 1,
                        ]);
                    }

                    // Új borítókép mentése

                    $card->cover_image = $path;
                    $card->save();
                }

                return [
                    'cover_image' => $card->cover_image,
                    'images' => $card->images()->get(),
                ];
            }
        );

        return response()->json([
            'message' => 'A borítókép sikeresen beállítva.',
            'cover_image' => $result['cover_image'],
            'images' => $result['images'],
        ]);
    }

}
