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
use GdImage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CardImageController extends Controller
{
    private const MAX_IMAGE_SIDE = 2000;
    private const WEBP_QUALITY = 85;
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
                'max:30720',
            ],
        ], [
            'image.required' =>
                'Válassz ki egy fényképet.',

            'image.image' =>
                'A feltöltött fájl nem érvényes kép.',

            'image.mimes' =>
                'Csak JPG, PNG és WEBP képek tölthetők fel.',

            'image.max' =>
                'A fénykép mérete legfeljebb 30 MB lehet.',
        ]);

        $file = $request->file('image');

        // Minden új fénykép optimalizált WebP-fájlként kerül mentésre.
        abort_unless(
            extension_loaded('gd')
                && function_exists('imagewebp')
                && (gd_info()['WebP Support'] ?? false),
            503,
            'A szerveren jelenleg nem érhető el a WebP képoptimalizálás.'
        );

        $filename = 'card-photo-' . Str::uuid() . '.webp';
        $disk = Storage::disk('card_images');
        $temporary = null;

        try {
            // Először ideiglenes fájlban készítjük el a WebP-képet.
            $input = $file->getRealPath();
            if ($input === false) {
                throw ValidationException::withMessages([
                    'image' => 'A feltöltött fénykép nem olvasható.',
                ]);
            }

            $temporary = tempnam(sys_get_temp_dir(), 'card-webp-');
            if ($temporary === false) {
                throw new RuntimeException('Nem hozható létre ideiglenes képfájl.');
            }

            $this->optimizeImage($input, $temporary);

            // Csak az ellenőrzött, optimalizált fájlt mentjük el.
            $stream = fopen($temporary, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Az optimalizált képfájl nem olvasható.');
            }
            try {
                if (!$disk->put($filename, $stream)) {
                    throw new RuntimeException('A képfájl mentése sikertelen.');
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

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
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return response()->json([
            'message' => 'A fénykép sikeresen feltöltve.',
            'image' => $result['image'],
            'cover_image' => $result['cover_image'],
        ], 201);
    }

    /* =====================================
       Automatikus képoptimalizálás
       ===================================== */

    private function optimizeImage(string $input, string $output): void
    {
        $info = @getimagesize($input);
        $type = $info[2] ?? null;

        if (!$info || !in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages([
                'image' => 'A fénykép nem érvényes JPG, PNG vagy WebP kép.',
            ]);
        }

        [$width, $height] = $info;
        if ($width < 1 || $height < 1) {
            throw ValidationException::withMessages([
                'image' => 'Érvénytelen képméret.',
            ]);
        }

        // A kis képeket nem nagyítjuk fel; megőrizzük a képarányt.
        $ratio = min(1.0, self::MAX_IMAGE_SIDE / max($width, $height));
        $newWidth = max(1, (int) round($width * $ratio));
        $newHeight = max(1, (int) round($height * $ratio));

        // A tömörített fájl mérete nem azonos a dekódolás memóriaigényével.
        // Konzervatív becsléssel előzzük meg a túl nagy képek feldolgozását.
        $estimate = 8.0 * $width * $height
            + 12.0 * $newWidth * $newHeight
            + 32 * 1024 * 1024;
        $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($width * (float) $height > 60000000
            || ($memoryLimit > 0 && $estimate + memory_get_usage(true) > $memoryLimit)) {
            throw ValidationException::withMessages([
                'image' => 'A fénykép felbontása túl nagy a biztonságos feldolgozáshoz. Válassz kisebb felbontású képet.',
            ]);
        }

        // JPEG-tájolás megőrzése, ha az EXIF bővítmény elérhető.
        $orientation = 1;
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $metadata = @exif_read_data($input, 'IFD0');
            $orientation = (int) ($metadata['Orientation'] ?? 1);
            unset($metadata);
        }

        $original = null;
        $canvas = null;
        try {
            $original = match ($type) {
                IMAGETYPE_JPEG => @imagecreatefromjpeg($input),
                IMAGETYPE_PNG => @imagecreatefrompng($input),
                IMAGETYPE_WEBP => @imagecreatefromwebp($input),
            };

            if (!$original instanceof GdImage) {
                throw ValidationException::withMessages([
                    'image' => 'A fénykép nem dekódolható. Válassz érvényes, nem animált képet.',
                ]);
            }

            $canvas = imagecreatetruecolor($newWidth, $newHeight);
            if (!$canvas instanceof GdImage) {
                throw new RuntimeException('A kép átméretezése sikertelen.');
            }

            // PNG és WebP képek átlátszóságának megőrzése.
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));

            if (!imagecopyresampled(
                $canvas, $original, 0, 0, 0, 0,
                $newWidth, $newHeight, $width, $height
            )) {
                throw new RuntimeException('A kép átméretezése sikertelen.');
            }

            $original = null;
            $canvas = $this->orientImage($canvas, $orientation);

            if (!imagewebp($canvas, $output, self::WEBP_QUALITY)) {
                throw new RuntimeException('A WebP-konvertálás sikertelen.');
            }

            // A GD egyes kimeneti hibáknál is visszaadhat true értéket.
            // Ezért a ténylegesen létrehozott fájlt külön ellenőrizzük.
            clearstatcache(true, $output);
            $check = @getimagesize($output);
            if (!$check || $check[2] !== IMAGETYPE_WEBP
                || $check[0] !== imagesx($canvas)
                || $check[1] !== imagesy($canvas)
                || !filesize($output)) {
                throw new RuntimeException('Az optimalizált kép ellenőrzése sikertelen.');
            }
        } finally {
            unset($original, $canvas);
        }
    }

    private function orientImage(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)
            && !imageflip($image, IMG_FLIP_HORIZONTAL)) {
            throw new RuntimeException('A kép tükrözése sikertelen.');
        }
        if ($orientation === 4 && !imageflip($image, IMG_FLIP_VERTICAL)) {
            throw new RuntimeException('A kép tükrözése sikertelen.');
        }

        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate(
            $image,
            $angle,
            imagecolorallocatealpha($image, 0, 0, 0, 127)
        );
        if (!$rotated instanceof GdImage) {
            throw new RuntimeException('A kép elforgatása sikertelen.');
        }
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
        return $rotated;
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
