<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;
use RuntimeException;
use Throwable;

class ImportCardImages extends Command
{
    protected $signature = 'cards:import-images {folder : Source folder} {--apply : Save images and database records}';
    protected $description = 'Match card images by filename. Without --apply, only preview.';

    private array $previewHashes = [];
    private array $previewCovers = [];

    public function handle(): int
    {
        $root = realpath($this->argument('folder'));
        if ($root === false || !is_dir($root)) {
            $this->error('Source folder not found. Check the path.');
            return self::FAILURE;
        }
        if (config('filesystems.disks.card_images.driver') !== 'local') {
            $this->error('The existing local card_images disk must be configured.');
            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $disk = Storage::disk('card_images');
        $this->info($apply ? 'IMPORT MODE' : 'PREVIEW MODE - no database or image writes');
        $this->line('Source: '.$root);
        $this->line('Database: '.DB::connection()->getDatabaseName());

        // Scan before writing anything. Do not follow symbolic links.
        try {
            $files = [];
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && !$file->isLink()) {
                    $files[] = $file->getPathname();
                }
            }
            sort($files, SORT_NATURAL | SORT_FLAG_CASE);
        } catch (Throwable $e) {
            $this->error('Cannot scan source: '.$e->getMessage());
            return self::FAILURE;
        }

        $counts = ['new' => 0, 'duplicate' => 0, 'unmatched' => 0,
            'unsupported' => 0, 'invalid' => 0, 'error' => 0];
        $covers = 0;
        $bytes = 0;
        $reportPath = storage_path('logs/card-image-import-'.now()->format('Ymd-His').'-'.Str::random(6).'.txt');
        $report = fopen($reportPath, 'xb');
        if ($report === false) {
            $this->error('Cannot create import report.');
            return self::FAILURE;
        }

        fwrite($report, ($apply ? 'IMPORT' : 'PREVIEW')."\nSource: $root\n\n");
        $progress = $this->output->createProgressBar(count($files));
        $progress->start();
        try {
            foreach ($files as $source) {
                $status = 'error';
                $message = '';
                $id = '';
                try {
                    $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
                    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                        $status = 'unsupported';
                    } elseif (!preg_match('/\A([A-Z])[ _-]?([0-9]{4,5})\z/i', pathinfo($source, PATHINFO_FILENAME), $match)) {
                        $status = 'unmatched';
                        $message = 'Filename does not contain an exact card ID';
                    } else {
                        $id = strtoupper($match[1]).' '.str_pad($match[2], 5, '0', STR_PAD_LEFT);
                        $imageInfo = @getimagesize($source);
                        $mimeExtensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                        $ext = $mimeExtensions[$imageInfo['mime'] ?? ''] ?? null;
                        if (!$ext || ($extension === 'jpeg' ? 'jpg' : $extension) !== $ext) {
                            $status = 'invalid';
                            $message = 'Unreadable image or extension does not match image type';
                        } else {
                            $hash = hash_file('sha256', $source);
                            if ($hash === false) {
                                throw new RuntimeException('Cannot read image');
                            }
                            [$status, $cover, $message] = $this->process($disk, $id, $source, $hash, $ext, $apply);
                            $covers += (int) $cover;
                            if ($status === 'new') {
                                $bytes += (int) filesize($source);
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $status = 'error';
                    $message = $e->getMessage();
                }
                $counts[$status]++;
                fwrite($report, "$status\t$id\t$source\t$message\n");
                $progress->advance();
            }
        } finally {
            $progress->finish();
            $this->newLine(2);
            fclose($report);
        }

        $summary = array_merge($counts, [
            'covers_set_or_repaired' => $covers,
            'new_image_bytes' => $bytes,
            'scanned_files' => count($files),
        ]);
        file_put_contents($reportPath, "\nSummary:\n".json_encode($summary, JSON_PRETTY_PRINT)."\n", FILE_APPEND);
        $this->table(['Result', 'Count'], array_map(
            fn ($key, $value) => [$key, $value], array_keys($summary), array_values($summary)
        ));
        $this->info('Report: '.$reportPath);
        return $counts['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function process($disk, string $id, string $source, string $hash, string $ext, bool $apply): array
    {
        $newFile = null;
        $work = function () use ($disk, $id, $source, $hash, $ext, $apply, &$newFile) {
            $query = DB::table('cards')->where('card_id', $id);
            $card = ($apply ? $query->lockForUpdate() : $query)->first();
            if (!$card) {
                return ['unmatched', false, 'Card ID not found in database'];
            }
            $id = $card->card_id;
            $cover = trim((string) $card->cover_image);
            $hasCover = $this->existingFile($disk, $cover);
            if (!$apply && isset($this->previewCovers[$id])) {
                $hasCover = true;
            }
            if (!$apply && isset($this->previewHashes[$id][$hash])) {
                return ['duplicate', false, 'Same image already found in source'];
            }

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
                if ($existingHash === $hash) {
                    $duplicate = $path;
                    break;
                }
            }

            if ($duplicate !== null) {
                $status = 'duplicate';
                $target = $duplicate;
            } else {
                $status = 'new';
                $target = 'card-photo-'.Str::uuid().'.'.$ext;
                if ($apply) {
                    if ($disk->exists($target)) {
                        throw new RuntimeException('Generated filename already exists');
                    }
                    $newFile = $target;
                    $stream = fopen($source, 'rb');
                    if ($stream === false) {
                        throw new RuntimeException('Cannot open source image');
                    }
                    try {
                        if (!$disk->put($target, $stream)) {
                            throw new RuntimeException('Image write failed');
                        }
                    } finally {
                        fclose($stream);
                    }
                    if (hash_file('sha256', $disk->path($target)) !== $hash) {
                        throw new RuntimeException('Copied image checksum differs');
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
            if (!$hasCover && $apply) {
                DB::table('cards')->where('card_id', $id)->update([
                    'cover_image' => $target,
                    'updated_at' => now(),
                ]);
            }
            if (!$apply) {
                $this->previewHashes[$id][$hash] = true;
                $this->previewCovers[$id] = true;
            }
            return [$status, !$hasCover, $status === 'duplicate' ? 'Existing: '.$target : ($apply ? $target : 'Would copy')];
        };

        if (!$apply) {
            return $work();
        }
        try {
            return DB::transaction($work);
        } catch (Throwable $e) {
            // Remove an unsuccessful new copy only if it is not referenced.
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
        // Only relative paths within the configured disk.
        if (str_starts_with($path, '/') || str_contains($path, '\\')
            || str_contains($path, ':') || str_contains($path, "\0")
            || in_array('..', explode('/', $path), true)) {
            return false;
        }
        return is_file($disk->path($path));
    }
}
