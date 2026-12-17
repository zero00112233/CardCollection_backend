<?php

namespace App\Console\Commands;

use FilesystemIterator;
use GdImage;
use Illuminate\Console\Command;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

class OptimizeCardImages extends Command
{
    protected $signature = 'cards:optimize-images
        {source : Original image folder}
        {destination : New or empty output folder}
        {--limit=0 : Process only the first N supported images (0 = all)}';

    protected $description = 'Create WebP copies of card images (max 2000 px, quality 85) without database writes.';

    private const MAX_SIDE = 2000;
    private const QUALITY = 85;
    private const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'webp' => 'image/webp',
    ];

    public function handle(): int
    {
        if (!extension_loaded('gd') || !function_exists('imagewebp')
            || !(gd_info()['WebP Support'] ?? false)) {
            $this->error('GD with WebP support is required.');
            return self::FAILURE;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($limit === false) {
            $this->error('--limit must be a non-negative integer.');
            return self::FAILURE;
        }
        $source = realpath($this->argument('source'));
        if ($source === false || !is_dir($source)) {
            $this->error('Source folder not found.');
            return self::FAILURE;
        }
        try {
            $destination = $this->destinationPath($source, $this->argument('destination'));
            $files = [];
            $counts = ['optimized' => 0, 'excluded_csere' => 0, 'unsupported' => 0,
                'collision' => 0, 'error' => 0];
            $targets = [];
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $source, FilesystemIterator::SKIP_DOTS
            ));
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen(rtrim($source, '/\\')) + 1);
                $parts = preg_split('~[/\\\\]~', $relative);
                $name = array_pop($parts);
                if (in_array('csere', array_map('strtolower', $parts), true)) {
                    $counts['excluded_csere']++;
                    continue;
                }
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (!isset(self::TYPES[$extension])) {
                    $counts['unsupported']++;
                    continue;
                }
                $targetRelative = implode(DIRECTORY_SEPARATOR, array_merge($parts, [pathinfo($name, PATHINFO_FILENAME).'.webp']));
                $key = strtolower(str_replace('\\', '/', $targetRelative));
                $targets[$key] = ($targets[$key] ?? 0) + 1;
                $files[] = [$file->getPathname(), $targetRelative, $extension, $key];
            }
            usort($files, fn ($a, $b) => strnatcasecmp($a[0], $b[0]));
            if ($files === []) {
                $this->error('No supported source images found.');
                return self::FAILURE;
            }
            if ($limit > 0) {
                $files = array_slice($files, 0, $limit);
            }
            if (!is_dir($destination) && !mkdir($destination, 0777, true) && !is_dir($destination)) {
                throw new RuntimeException('Cannot create destination folder.');
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $exif = function_exists('exif_read_data');
        if (!$exif) {
            $this->warn('EXIF extension is disabled. JPEG rotation metadata cannot be applied. Check orientation in the sample or enable extension=exif before the full run.');
        }
        $this->info('OPTIMIZATION ONLY - no database writes');
        $this->line('Source: '.$source);
        $this->line('Destination: '.$destination);
        $this->line('WebP / 2000 px maximum / quality 85 / no upscaling');
        $this->line('Csere subfolders are excluded.');
        $reportPath = storage_path('logs/card-image-optimize-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.txt');
        $report = fopen($reportPath, 'xb');
        if ($report === false) {
            $this->error('Cannot create report.');
            return self::FAILURE;
        }
        fwrite($report, "Source: $source\nDestination: $destination\nEXIF support: ".($exif ? 'yes' : 'no')."\n\n");
        $before = 0;
        $after = 0;
        $progress = $this->output->createProgressBar(count($files));
        $progress->start();
        try {
            foreach ($files as [$input, $relative, $extension, $key]) {
                try {
                    if ($targets[$key] > 1) {
                        $counts['collision']++;
                        fwrite($report, "collision\t$input\t$relative\n");
                        continue;
                    }
                    $target = $destination.DIRECTORY_SEPARATOR.$relative;
                    [$oldBytes, $newBytes, $width, $height] = $this->convert($input, $target, $extension);
                    $counts['optimized']++;
                    $before += $oldBytes;
                    $after += $newBytes;
                    fwrite($report, "optimized\t$input\t$relative\t{$width}x{$height}\t$oldBytes\t$newBytes\n");
                } catch (Throwable $e) {
                    $counts['error']++;
                    fwrite($report, "error\t$input\t".$e->getMessage()."\n");
                } finally {
                    $progress->advance();
                }
            }
        } finally {
            $progress->finish();
            $this->newLine(2);
            fclose($report);
        }
        $summary = array_merge($counts, [
            'original_bytes' => $before,
            'optimized_bytes' => $after,
            'reduction_percent' => $before > 0 ? round(100 * (1 - $after / $before), 2) : 0,
            'attempted_images' => count($files),
        ]);
        file_put_contents($reportPath, "\nSummary:\n".json_encode($summary, JSON_PRETTY_PRINT)."\n", FILE_APPEND);
        $this->table(['Result', 'Count'], array_map(fn ($k, $v) => [$k, $v], array_keys($summary), array_values($summary)));
        $this->info('Report: '.$reportPath);
        return $counts['error'] > 0 || $counts['collision'] > 0 || $counts['optimized'] === 0
            ? self::FAILURE : self::SUCCESS;
    }

    private function destinationPath(string $source, string $requested): string
    {
        $requested = rtrim($requested, '/\\');
        if ($requested === '' || in_array(basename($requested), ['.', '..'], true)) {
            throw new RuntimeException('Choose a separate output folder.');
        }
        $parent = realpath(dirname($requested));
        if ($parent === false || !is_dir($parent)) {
            throw new RuntimeException('The parent of the destination must already exist.');
        }
        $destination = rtrim($parent, '/\\').DIRECTORY_SEPARATOR.basename($requested);
        if (is_link($destination)) {
            throw new RuntimeException('Destination cannot be a symbolic link.');
        }
        if (file_exists($destination)) {
            $resolved = realpath($destination);
            if ($resolved === false || !is_dir($resolved)) {
                throw new RuntimeException('Destination is not a directory.');
            }
            $destination = $resolved;
        }
        $a = $this->normalizedPath($source);
        $b = $this->normalizedPath($destination);
        if ($a === $b || str_starts_with($b.'/', $a.'/') || str_starts_with($a.'/', $b.'/')) {
            throw new RuntimeException('Source and destination must be separate, non-overlapping folders.');
        }
        if (is_dir($destination)) {
            $existing = new FilesystemIterator($destination, FilesystemIterator::SKIP_DOTS);
            if ($existing->valid()) {
                throw new RuntimeException('Destination is not empty. Choose a new folder to avoid overwriting anything.');
            }
        }
        return $destination;
    }

    private function normalizedPath(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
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
