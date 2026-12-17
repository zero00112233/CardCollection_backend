<?php

namespace App\Console\Commands;

use FilesystemIterator;
use GdImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

class ImportNotionImages extends Command
{
    protected $signature = 'cards:import-notion-images
        {folder : Notion export root folder}
        {--csv= : Optional explicit CSV path}
        {--apply : Save images and database records}
        {--allow-cover-id-mismatch=* : Confirm a specific card ID after manually checking its cover}';

    protected $description = 'Import optimized Notion photos using the CSV card IDs and the cover image folders. Preview by default.';

    private const MAX_SIDE = 2000;
    private const QUALITY = 85;
    private const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'webp' => 'image/webp',
    ];

    private array $previewHashes = [];
    private array $previewCovers = [];

    public function handle(): int
    {
        if (!extension_loaded('gd') || !function_exists('imagewebp')
            || !(gd_info()['WebP Support'] ?? false)) {
            $this->error('GD with WebP support is required.');
            return self::FAILURE;
        }
        if (!function_exists('exif_read_data')) {
            $this->error('Enable PHP EXIF support before importing JPEG images.');
            return self::FAILURE;
        }
        if (config('filesystems.disks.card_images.driver') !== 'local') {
            $this->error('The existing local card_images disk must be configured.');
            return self::FAILURE;
        }
        $root = realpath($this->argument('folder'));
        if ($root === false || !is_dir($root)) {
            $this->error('Notion export folder not found.');
            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $disk = Storage::disk('card_images');
        $allowed = [];
        foreach ($this->option('allow-cover-id-mismatch') as $value) {
            $id = $this->canonicalId($value);
            if ($id === null) {
                $this->error('Invalid explicitly confirmed card ID: '.$value);
                return self::FAILURE;
            }
            $allowed[$id] = true;
        }

        try {
            $csv = $this->findCsv($root);
            $rows = $this->readCsv($csv, $root);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info($apply ? 'IMPORT MODE' : 'PREVIEW MODE - no database or live image writes');
        $this->line('Source: '.$root);
        $this->line('CSV: '.$csv);
        $this->line('Database: '.DB::connection()->getDatabaseName());
        $this->line('WebP / 2000 px maximum / quality 85 / no upscaling');
        $this->line('Existing valid covers are preserved.');

        $reportPath = storage_path('logs/notion-image-import-'.now()->format('Ymd-His').'-'.Str::random(6).'.txt');
        $report = fopen($reportPath, 'xb');
        if ($report === false) {
            $this->error('Cannot create import report.');
            return self::FAILURE;
        }
        $counts = [
            'csv_rows' => count($rows), 'matched_cards' => 0,
            'missing_card' => 0, 'skipped_rows' => 0,
            'new' => 0, 'duplicate' => 0, 'unassigned_photos' => 0,
            'error' => 0, 'covers_set_or_repaired' => 0,
            'new_image_bytes' => 0, 'scanned_photos' => 0,
        ];
        $work = [];
        $claimed = [];
        $tempDir = null;
        fwrite($report, ($apply ? 'IMPORT' : 'PREVIEW')."\nSource: $root\nCSV: $csv\n\n");

        try {
            // Validate every CSV row and its ownership before processing photos.
            $idCounts = [];
            $folderCounts = [];
            foreach ($rows as $row) {
                if ($row['id'] !== null) {
                    $idCounts[$row['id']] = ($idCounts[$row['id']] ?? 0) + 1;
                }
                if ($row['folder'] !== null) {
                    $key = $this->pathKey($row['folder']);
                    $folderCounts[$key] = ($folderCounts[$key] ?? 0) + 1;
                }
            }

            foreach ($rows as $row) {
                $id = $row['id'];
                $cover = $row['cover'];
                $folder = $row['folder'];
                $problem = $row['problem'];
                if ($problem === null && ($idCounts[$id] ?? 0) !== 1) {
                    $problem = 'Duplicate CSV card ID; not guessing.';
                }
                if ($problem === null && ($folderCounts[$this->pathKey($folder)] ?? 0) !== 1) {
                    $problem = 'Image folder is assigned to multiple CSV rows.';
                }
                if ($problem === null) {
                    $coverId = $this->filenameId($cover);
                    if ($coverId !== null && $coverId !== $id && !isset($allowed[$id])) {
                        $problem = 'Cover filename identifies '.$coverId.' instead of '.$id
                            .'; verify manually before importing this folder.';
                    }
                }
                if ($problem !== null) {
                    $counts['skipped_rows']++;
                    $this->log($report, 'skipped_row', $id ?? $row['raw_id'], $row['raw_cover'], $problem);
                    continue;
                }

                $card = DB::table('cards')->where('card_id', $id)->first(['card_id']);
                if (!$card) {
                    $counts['missing_card']++;
                    $this->log($report, 'missing_card', $id, $cover, 'Card ID not found in database.');
                    continue;
                }

                $counts['matched_cards']++;
                $photos = [];
                foreach (new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS) as $file) {
                    if (!$file->isFile() || $file->isLink()
                        || !isset(self::TYPES[strtolower($file->getExtension())])) {
                        continue;
                    }
                    $path = $file->getRealPath();
                    if ($path === false || !$this->inside($root, $path)) {
                        continue;
                    }
                    $photos[] = $path;
                }
                // The exact CSV cover is always first. Other images use natural filename order.
                usort($photos, function ($a, $b) use ($cover) {
                    $aCover = $this->pathKey($a) === $this->pathKey($cover);
                    $bCover = $this->pathKey($b) === $this->pathKey($cover);
                    return $aCover !== $bCover ? ($aCover ? -1 : 1) : strnatcasecmp($a, $b);
                });
                foreach ($photos as $photo) {
                    $isCover = $this->pathKey($photo) === $this->pathKey($cover);
                    $otherId = $this->filenameId($photo);
                    if (!$isCover && $otherId !== null && $otherId !== $id) {
                        // An explicit confirmation also permits variants of the confirmed cover ID,
                        // but never other conflicting IDs in the folder.
                        $confirmedCoverId = $this->filenameId($cover);
                        if (!isset($allowed[$id]) || $otherId !== $confirmedCoverId) {
                            $this->log($report, 'conflicting_photo', $id, $photo,
                                'Filename identifies '.$otherId.'; not imported.');
                            continue;
                        }
                    }
                    $claimed[$this->pathKey($photo)] = true;
                    $work[] = [$id, $photo, $isCover];
                }
            }

            // Inventory all exported photos, including those in skipped or unmatched folders.
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $root, FilesystemIterator::SKIP_DOTS
            )) as $file) {
                if (!$file->isFile() || $file->isLink()
                    || !isset(self::TYPES[strtolower($file->getExtension())])) {
                    continue;
                }
                $counts['scanned_photos']++;
                $path = $file->getRealPath();
                if ($path === false || !isset($claimed[$this->pathKey($path)])) {
                    $counts['unassigned_photos']++;
                    $this->log($report, 'unassigned_photo', '', $file->getPathname(), 'Not included in this import.');
                }
            }

            if ($work !== []) {
                $tempDir = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'notion-images-'.Str::uuid();
                if (!mkdir($tempDir, 0700)) {
                    throw new RuntimeException('Cannot create temporary optimization directory.');
                }
                $temp = $tempDir.DIRECTORY_SEPARATOR.'photo.webp';
                $progress = $this->output->createProgressBar(count($work));
                $progress->start();
                try {
                    foreach ($work as [$id, $source, $isCover]) {
                        try {
                            $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
                            $this->convert($source, $temp, $extension);
                            $originalHash = hash_file('sha256', $source);
                            $optimizedHash = hash_file('sha256', $temp);
                            if ($originalHash === false || $optimizedHash === false) {
                                throw new RuntimeException('Cannot calculate image checksum.');
                            }

                            [$status, $coverSet, $message] = $this->process(
                                $disk, $id, $temp, $originalHash, $optimizedHash, $isCover, $apply
                            );
                            $counts[$status]++;
                            $counts['covers_set_or_repaired'] += (int) $coverSet;
                            if ($status === 'new') {
                                $counts['new_image_bytes'] += (int) filesize($temp);
                            }
                            $this->log($report, $status, $id, $source,
                                ($isCover ? 'CSV cover; ' : '').$message.($coverSet ? '; cover set/repaired' : ''));
                        } catch (Throwable $e) {
                            $counts['error']++;
                            $this->log($report, 'error', $id, $source, $e->getMessage());
                        } finally {
                            if (is_file($temp) && !unlink($temp)) {
                                throw new RuntimeException('Cannot remove temporary WebP file.');
                            }
                            $progress->advance();
                        }
                    }
                } finally {
                    $progress->finish();
                    $this->newLine(2);
                }
            }
        } catch (Throwable $e) {
            $counts['error']++;
            $this->error($e->getMessage());
            $this->log($report, 'error', '', '', $e->getMessage());
        } finally {
            if ($tempDir !== null && is_dir($tempDir)) {
                if (is_file($tempDir.DIRECTORY_SEPARATOR.'photo.webp')) {
                    @unlink($tempDir.DIRECTORY_SEPARATOR.'photo.webp');
                }
                @rmdir($tempDir);
            }
            fwrite($report, "\nSummary:\n".json_encode($counts, JSON_PRETTY_PRINT)."\n");
            fclose($report);
        }

        $this->table(['Result', 'Count'], array_map(
            fn ($key, $value) => [$key, $value], array_keys($counts), array_values($counts)
        ));
        $this->info('Report: '.$reportPath);
        if ($counts['skipped_rows'] || $counts['missing_card'] || $counts['unassigned_photos']) {
            $this->warn('Some photos or CSV rows were not imported. Review the report.');
        }
        return $counts['error'] > 0 || $work === [] ? self::FAILURE : self::SUCCESS;
    }

    private function findCsv(string $root): string
    {
        $explicit = $this->option('csv');
        if ($explicit !== null && $explicit !== '') {
            $path = realpath($explicit);
            if ($path === false) {
                $path = realpath($root.DIRECTORY_SEPARATOR.$explicit);
            }
            if ($path === false || !is_file($path) || !$this->inside($root, $path)) {
                throw new RuntimeException('CSV must be a file inside the Notion export folder.');
            }
            return $path;
        }
        $csvs = [];
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isFile() && !$file->isLink() && strtolower($file->getExtension()) === 'csv') {
                $csvs[] = $file->getRealPath();
            }
        }
        $all = array_values(array_filter($csvs, fn ($p) => str_ends_with(strtolower($p), '_all.csv')));
        if (count($all) === 1) {
            return $all[0];
        }
        if (count($csvs) === 1) {
            return $csvs[0];
        }
        throw new RuntimeException('Cannot choose a unique CSV. Use --csv with its full path.');
    }

    private function readCsv(string $csv, string $root): array
    {
        $handle = fopen($csv, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot open CSV.');
        }
        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            if (!$header) {
                throw new RuntimeException('CSV is empty.');
            }
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            $header = array_map(fn ($value) => trim((string) $value), $header);
            $idIndex = array_search('ID', $header, true);
            $coverIndex = array_search('Borítókép', $header, true);
            if ($idIndex === false || $coverIndex === false) {
                throw new RuntimeException('Required CSV columns: ID and Borítókép.');
            }
            $rows = [];
            while (($fields = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($fields === [null]) {
                    continue;
                }
                $rawId = (string) ($fields[$idIndex] ?? '');
                $rawCover = trim((string) ($fields[$coverIndex] ?? ''));
                $id = $this->canonicalId($rawId);
                $cover = null;
                $folder = null;
                $problem = null;
                try {
                    // Notion exports UTF-8 percent-encoded relative file paths.
                    $relative = str_replace('\\', '/', rawurldecode($rawCover));
                    if ($relative === '' || str_starts_with($relative, '/')
                        || str_contains($relative, ':') || str_contains($relative, "\0")
                        || str_contains($relative, "\n") || in_array('..', explode('/', $relative), true)) {
                        throw new RuntimeException('Invalid relative cover path.');
                    }
                    $candidate = dirname($csv).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    $resolved = realpath($candidate);
                    if ($resolved === false || !is_file($resolved) || is_link($candidate)
                        || !$this->inside($root, $resolved)
                        || !isset(self::TYPES[strtolower(pathinfo($resolved, PATHINFO_EXTENSION))])) {
                        throw new RuntimeException('Referenced cover image is missing or unsupported.');
                    }
                    $cover = $resolved;
                    $folder = dirname($resolved);
                    if ($this->pathKey($folder) === $this->pathKey($root)) {
                        throw new RuntimeException('Cover is not located in an individual image folder.');
                    }
                    if ($id === null) {
                        throw new RuntimeException('Invalid card ID.');
                    }
                } catch (Throwable $e) {
                    $problem = $e->getMessage();
                }
                $rows[] = [
                    'id' => $id, 'raw_id' => $rawId, 'raw_cover' => $rawCover,
                    'cover' => $cover, 'folder' => $folder, 'problem' => $problem,
                ];
            }
            if ($rows === []) {
                throw new RuntimeException('No card rows in CSV.');
            }
            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private function canonicalId(string $value): ?string
    {
        if (!preg_match('/\A([A-Z])[\s_-]*([0-9]{4,5})\z/i', trim($value), $match)) {
            return null;
        }
        return strtoupper($match[1]).' '.str_pad($match[2], 5, '0', STR_PAD_LEFT);
    }

    private function filenameId(string $filename): ?string
    {
        if (!preg_match('/\A([A-Z])[ _-]*([0-9]{4,5})(?=\z|[ _.-])/',
            strtoupper(pathinfo($filename, PATHINFO_FILENAME)), $match)) {
            return null;
        }
        return $this->canonicalId($match[1].' '.$match[2]);
    }

    private function pathKey(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        return PHP_OS_FAMILY === 'Windows' ? mb_strtolower($path, 'UTF-8') : $path;
    }

    private function inside(string $root, string $path): bool
    {
        return str_starts_with($this->pathKey($path), $this->pathKey($root).'/');
    }

    private function log($report, string $status, string $id, string $source, string $message): void
    {
        fwrite($report, implode("\t", [$status, $id, $source, str_replace(["\r", "\n"], ' ', $message)])."\n");
    }

    private function process($disk, string $id, string $source, string $originalHash,
        string $optimizedHash, bool $isCover, bool $apply): array
    {
        $newFile = null;
        $work = function () use ($disk, $id, $source, $originalHash, $optimizedHash, $isCover, $apply, &$newFile) {
            $query = DB::table('cards')->where('card_id', $id);
            $card = ($apply ? $query->lockForUpdate() : $query)->first();
            if (!$card) {
                throw new RuntimeException('Card disappeared after CSV validation.');
            }
            $id = $card->card_id;
            $cover = trim((string) $card->cover_image);
            $hasCover = $this->existingFile($disk, $cover)
                || (!$apply && isset($this->previewCovers[$id]));

            // Compare against both the existing cover and all existing gallery files.
            $images = DB::table('card_images')->where('card_id', $id)->get(['image_path', 'sort_order']);
            $paths = array_unique(array_merge([$cover], $images->pluck('image_path')->all()));
            $duplicate = null;
            foreach ($paths as $path) {
                $path = trim((string) $path);
                if (!$this->existingFile($disk, $path)) {
                    continue;
                }
                $existingHash = hash_file('sha256', $disk->path($path));
                if ($existingHash === false) {
                    throw new RuntimeException('Cannot read existing image: '.$path);
                }
                if ($existingHash === $originalHash || $existingHash === $optimizedHash) {
                    $duplicate = $path;
                    break;
                }
            }
            if (!$apply && $duplicate === null) {
                $duplicate = $this->previewHashes[$id][$originalHash]
                    ?? $this->previewHashes[$id][$optimizedHash] ?? null;
            }

            if ($duplicate !== null) {
                $status = 'duplicate';
                $target = $duplicate;
            } else {
                $status = 'new';
                $target = 'card-photo-'.Str::uuid().'.webp';
                if ($apply) {
                    if ($disk->exists($target)) {
                        throw new RuntimeException('Generated filename already exists.');
                    }
                    $newFile = $target;
                    $stream = fopen($source, 'rb');
                    if ($stream === false) {
                        throw new RuntimeException('Cannot open optimized image.');
                    }
                    try {
                        if (!$disk->put($target, $stream)) {
                            throw new RuntimeException('Image write failed.');
                        }
                    } finally {
                        fclose($stream);
                    }
                    if (hash_file('sha256', $disk->path($target)) !== $optimizedHash) {
                        throw new RuntimeException('Copied image checksum differs.');
                    }
                    $lastOrder = $images->max('sort_order');
                    DB::table('card_images')->insert([
                        'card_id' => $id,
                        'image_path' => $target,
                        'alt_text' => null,
                        'caption' => null,
                        'sort_order' => $lastOrder === null ? 0 : (int) $lastOrder + 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // Repair a missing cover only with the exact cover designated by the CSV.
            // If that photo fails, do not choose a different image automatically.
            $setCover = !$hasCover && $isCover;
            if ($setCover && $apply) {
                DB::table('cards')->where('card_id', $id)->update([
                    'cover_image' => $target,
                    'updated_at' => now(),
                ]);
            }
            if (!$apply) {
                $this->previewHashes[$id][$originalHash] = $target;
                $this->previewHashes[$id][$optimizedHash] = $target;
                if ($setCover) {
                    $this->previewCovers[$id] = true;
                }
            }

            return [$status, $setCover,
                $status === 'duplicate' ? 'Existing: '.$target : ($apply ? $target : 'Would import optimized WebP')];
        };

        if (!$apply) {
            return $work();
        }
        try {
            return DB::transaction($work);
        } catch (Throwable $e) {
            // Never remove existing photos. Only clean up a new unreferenced copy.
            if ($newFile !== null) {
                try {
                    $referenced = DB::table('cards')->where('cover_image', $newFile)->exists()
                        || DB::table('card_images')->where('image_path', $newFile)->exists();
                    if (!$referenced && $disk->exists($newFile)) {
                        $disk->delete($newFile);
                    }
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $e;
        }
    }

    private function existingFile($disk, string $path): bool
    {
        if ($path === '' || strcasecmp($path, 'card.jpg') === 0) {
            return false;
        }
        if (str_starts_with($path, '/') || str_contains($path, '\\')
            || str_contains($path, ':') || str_contains($path, "\0")
            || in_array('..', explode('/', $path), true)) {
            return false;
        }
        return is_file($disk->path($path));
    }

    private function convert(string $input, string $target, string $extension): array
    {
        $info = @getimagesize($input);
        if (!$info || ($info['mime'] ?? '') !== self::TYPES[$extension]) {
            throw new RuntimeException('Invalid image or mismatched extension.');
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1) {
            throw new RuntimeException('Invalid image dimensions.');
        }
        $ratio = min(1.0, self::MAX_SIDE / max($width, $height));
        $newWidth = max(1, (int) round($width * $ratio));
        $newHeight = max(1, (int) round($height * $ratio));
        // Conservative bound: one large decoded image and small resize/rotation buffers.
        $estimate = 8.0 * $width * $height + 12.0 * $newWidth * $newHeight + 32 * 1024 * 1024;
        $limit = $this->memoryLimit();
        if ($width * (float) $height > 60000000 || ($limit > 0 && $estimate + memory_get_usage(true) > $limit)) {
            throw new RuntimeException('Image too large for safe GD processing with current memory limit.');
        }
        $orientation = 1;
        if (self::TYPES[$extension] === 'image/jpeg' && function_exists('exif_read_data')) {
            $metadata = @exif_read_data($input, 'IFD0');
            $orientation = (int) ($metadata['Orientation'] ?? 1);
            unset($metadata);
        }
        $original = null;
        $canvas = null;
        $temp = null;
        try {
            $original = match (self::TYPES[$extension]) {
                'image/jpeg' => @imagecreatefromjpeg($input),
                'image/png' => @imagecreatefrompng($input),
                'image/webp' => @imagecreatefromwebp($input),
            };
            if (!$original instanceof GdImage) {
                throw new RuntimeException('Cannot decode image.');
            }
            $canvas = imagecreatetruecolor($newWidth, $newHeight);
            if (!$canvas instanceof GdImage) {
                throw new RuntimeException('Cannot allocate resized image.');
            }
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
            if (!imagecopyresampled($canvas, $original, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height)) {
                throw new RuntimeException('Resize failed.');
            }
            $original = null;
            $canvas = $this->orient($canvas, $orientation);
            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create output subfolder.');
            }
            if (file_exists($target) || is_link($target)) {
                throw new RuntimeException('Output already exists; not overwriting.');
            }
            $temp = tempnam($dir, 'opt-');
            if ($temp === false || !imagewebp($canvas, $temp, self::QUALITY)) {
                throw new RuntimeException('WebP encoding failed.');
            }
            $check = @getimagesize($temp);
            clearstatcache(true, $temp);
            $size = filesize($temp);
            $oldSize = filesize($input);
            if (!$check || $check['mime'] !== 'image/webp' || $check[0] !== imagesx($canvas)
                || $check[1] !== imagesy($canvas) || !$size || $oldSize === false) {
                throw new RuntimeException('Encoded image verification failed.');
            }
            if (!rename($temp, $target)) {
                throw new RuntimeException('Cannot save verified image.');
            }
            $temp = null;
            return [$oldSize, $size, $check[0], $check[1]];
        } finally {
            if (is_string($temp) && is_file($temp)) {
                @unlink($temp);
            }
            unset($original, $canvas);
        }
    }

    private function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true) && !imageflip($image, IMG_FLIP_HORIZONTAL)) {
            throw new RuntimeException('EXIF horizontal flip failed.');
        }
        if ($orientation === 4 && !imageflip($image, IMG_FLIP_VERTICAL)) {
            throw new RuntimeException('EXIF vertical flip failed.');
        }
        $angle = match ($orientation) {
            3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, imagecolorallocatealpha($image, 0, 0, 0, 127));
        if (!$rotated instanceof GdImage) {
            throw new RuntimeException('EXIF rotation failed.');
        }
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
        return $rotated;
    }

    private function memoryLimit(): float
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '-1' || $value === '') {
            return -1;
        }
        $multiplier = match (strtolower(substr($value, -1))) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1,
        };
        return (float) $value * $multiplier;
    }
}
