<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

class ImportNotionDescriptions extends Command
{
    protected $signature = 'cards:import-notion-descriptions
        {folder : Notion export root folder}
        {--csv= : Optional explicit CSV path}
        {--apply : Save descriptions in the database}';

    protected $description = 'Import plain-text descriptions from Notion Markdown exports; preview by default. Existing descriptions are preserved.';

    public function handle(): int
    {
        $root = realpath($this->argument('folder'));
        if ($root === false || !is_dir($root)) {
            $this->error('Notion export folder not found.');
            return self::FAILURE;
        }
        if (!Schema::hasColumn('cards', 'description')) {
            $this->error('The cards.description column does not exist. No changes were made.');
            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $counts = [
            'csv_rows' => 0, 'markdown_files' => 0,
            'matched_pages' => 0, 'no_description' => 0,
            'new' => 0, 'unchanged' => 0, 'existing_preserved' => 0,
            'missing_card' => 0, 'unmatched' => 0,
            'ambiguous' => 0, 'error' => 0,
        ];

        $reportPath = storage_path('logs/notion-description-import-'.now()->format('Ymd-His').'-'.Str::random(6).'.txt');
        $report = fopen($reportPath, 'xb');
        if ($report === false) {
            $this->error('Cannot create import report.');
            return self::FAILURE;
        }

        try {
            $csv = $this->findCsv($root);
            $rows = $this->readCsv($csv, $root);
            $counts['csv_rows'] = count($rows);

            $this->info($apply ? 'IMPORT MODE' : 'PREVIEW MODE - no database writes');
            $this->line('Source: '.$root);
            $this->line('CSV: '.$csv);
            $this->line('Database: '.DB::connection()->getDatabaseName());
            $this->line('Existing descriptions are preserved. Markdown formatting is converted to readable plain text.');
            fwrite($report, ($apply ? 'IMPORT' : 'PREVIEW')."\nSource: $root\nCSV: $csv\n\n");

            $byCover = [];
            $idCounts = [];
            foreach ($rows as $row) {
                if ($row['id'] !== null) {
                    $idCounts[$row['id']] = ($idCounts[$row['id']] ?? 0) + 1;
                }
                if ($row['cover'] !== null) {
                    $byCover[$row['cover']][] = $row;
                }
            }

            // Match Markdown pages to the CSV using the exact decoded cover reference,
            // not the title or the number appearing in the photo filename.
            $pages = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $root, FilesystemIterator::SKIP_DOTS
            )) as $file) {
                if (!$file->isFile() || $file->isLink() || strtolower($file->getExtension()) !== 'md') {
                    continue;
                }
                $counts['markdown_files']++;
                $path = $file->getRealPath();
                if ($path === false || !$this->inside($root, $path)) {
                    $counts['unmatched']++;
                    $this->log($report, 'unmatched', '', $file->getPathname(), 'Path is outside the export.');
                    continue;
                }
                try {
                    $markdown = file_get_contents($path);
                    if ($markdown === false) {
                        throw new RuntimeException('Cannot read Markdown file.');
                    }
                    $markdown = $this->normaliseText($markdown);

                    if (!preg_match('/^\h*Borítókép\h*:\h*(.+)$/miu', $markdown, $m)) {
                        $counts['unmatched']++;
                        $this->log($report, 'unmatched', '', $path, 'No Borítókép reference.');
                        continue;
                    }
                    $coverKey = $this->coverKey($root, dirname($path), trim($m[1]));
                    $matches = $coverKey !== null ? ($byCover[$coverKey] ?? []) : [];
                    if (count($matches) !== 1) {
                        $status = count($matches) > 1 ? 'ambiguous' : 'unmatched';
                        $counts[$status]++;
                        $this->log($report, $status, '', $path, 'Cover reference not mapped to exactly one CSV row.');
                        continue;
                    }

                    $row = $matches[0];
                    $id = $row['id'];
                    if ($id === null || ($idCounts[$id] ?? 0) !== 1) {
                        $counts['ambiguous']++;
                        $this->log($report, 'ambiguous', $id ?? '', $path, 'Invalid or duplicate CSV card ID.');
                        continue;
                    }

                    $pages[$id][] = ['path' => $path, 'row' => $row, 'markdown' => $markdown];
                } catch (Throwable $e) {
                    $counts['error']++;
                    $this->log($report, 'error', '', $path, $e->getMessage());
                }
            }

            foreach ($pages as $id => $mapped) {
                if (count($mapped) !== 1) {
                    foreach ($mapped as $page) {
                        $counts['ambiguous']++;
                        $this->log($report, 'ambiguous', $id, $page['path'], 'More than one Markdown page maps to this card.');
                    }
                    continue;
                }

                $page = $mapped[0];
                $counts['matched_pages']++;
                try {
                    $text = $this->extractDescription($page['markdown']);
                    if ($text === null || $text === '') {
                        $counts['no_description']++;
                        $this->log($report, 'no_description', $id, $page['path'], 'No recognised heading or no description text.');
                        continue;
                    }
                    // A normal MySQL TEXT column supports up to 65,535 bytes.
                    if (strlen($text) > 65535) {
                        throw new RuntimeException('Description exceeds safe TEXT column length; review manually.');
                    }

                    $work = function () use ($id, $text, $apply) {
                        $query = DB::table('cards')->where('card_id', $id);
                        $card = ($apply ? $query->lockForUpdate() : $query)->first(['card_id', 'description']);
                        if (!$card) {
                            return 'missing_card';
                        }
                        $existing = trim((string) $card->description);
                        if ($existing === $text) {
                            return 'unchanged';
                        }
                        if ($existing !== '') {
                            return 'existing_preserved';
                        }
                        if ($apply) {
                            DB::table('cards')->where('card_id', $card->card_id)->update([
                                'description' => $text,
                                'updated_at' => now(),
                            ]);
                        }
                        return 'new';
                    };

                    $status = $apply ? DB::transaction($work) : $work();
                    $counts[$status]++;
                    $this->log($report, $status, $id, $page['path'],
                        $page['row']['name'].'; '.mb_strlen($text, 'UTF-8').' characters');
                    if ($status === 'new') {
                        // Full extracted text is included for review before --apply.
                        fwrite($report, "----- DESCRIPTION $id -----\n$text\n----- END DESCRIPTION -----\n\n");
                    }
                } catch (Throwable $e) {
                    $counts['error']++;
                    $this->log($report, 'error', $id, $page['path'], $e->getMessage());
                }
            }

            foreach ($rows as $row) {
                if ($row['id'] !== null && !isset($pages[$row['id']])) {
                    $this->log($report, 'unmapped_csv_row', $row['id'], $row['name'], 'No uniquely matched Markdown page.');
                }
            }
        } catch (Throwable $e) {
            $counts['error']++;
            $this->error($e->getMessage());
            $this->log($report, 'error', '', '', $e->getMessage());
        } finally {
            fwrite($report, "\nSummary:\n".json_encode($counts, JSON_PRETTY_PRINT)."\n");
            fclose($report);
        }

        $this->table(['Result', 'Count'], array_map(
            fn ($key, $value) => [$key, $value], array_keys($counts), array_values($counts)
        ));
        $this->info('Report: '.$reportPath);
        return $counts['error'] > 0 || $counts['matched_pages'] === 0 ? self::FAILURE : self::SUCCESS;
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
                throw new RuntimeException('CSV must be a file inside the Notion export.');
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
        if (count($all) === 1) return $all[0];
        if (count($csvs) === 1) return $csvs[0];
        throw new RuntimeException('Cannot choose a unique CSV. Use --csv with its full path.');
    }

    private function readCsv(string $csv, string $root): array
    {
        $handle = fopen($csv, 'rb');
        if ($handle === false) throw new RuntimeException('Cannot open CSV.');
        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            if (!$header) throw new RuntimeException('CSV is empty.');
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            $header = array_map(fn ($v) => trim((string) $v), $header);
            $idIndex = array_search('ID', $header, true);
            $coverIndex = array_search('Borítókép', $header, true);
            $nameIndex = array_search('Megnevezés', $header, true);
            if ($idIndex === false || $coverIndex === false) {
                throw new RuntimeException('Required CSV columns: ID and Borítókép.');
            }
            $rows = [];
            while (($fields = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($fields === [null]) continue;
                $rows[] = [
                    'id' => $this->canonicalId((string) ($fields[$idIndex] ?? '')),
                    'cover' => $this->coverKey($root, dirname($csv), (string) ($fields[$coverIndex] ?? '')),
                    'name' => $nameIndex !== false ? (string) ($fields[$nameIndex] ?? '') : '',
                ];
            }
            if ($rows === []) throw new RuntimeException('No card rows in CSV.');
            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private function canonicalId(string $value): ?string
    {
        if (!preg_match('/\A([A-Z])[\s_-]*([0-9]{4,5})\z/i', trim($value), $m)) return null;
        return strtoupper($m[1]).' '.str_pad($m[2], 5, '0', STR_PAD_LEFT);
    }

    private function coverKey(string $root, string $base, string $reference): ?string
    {
        $reference = trim($reference);
        if (preg_match('/^\[[^\]]*\]\((.+)\)$/u', $reference, $m)) {
            $reference = $m[1];
        }
        $relative = str_replace('\\', '/', rawurldecode(trim($reference, " \t<>")));
        if ($relative === '' || str_starts_with($relative, '/')
            || str_contains($relative, ':') || str_contains($relative, "\0")
            || str_contains($relative, "\n") || in_array('..', explode('/', $relative), true)) {
            return null;
        }
        $parts = array_values(array_filter(explode('/', $relative), fn ($part) => $part !== '' && $part !== '.'));
        if ($parts === []) return null;

        // Only the exported reference is needed. The photo itself is never read or changed.
        $path = rtrim($base, '/\\').'/'.implode('/', $parts);
        return $this->inside($root, $path) ? $this->pathKey($path) : null;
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

    private function normaliseText(string $text): string
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    private function extractDescription(string $markdown): ?string
    {
        $lines = explode("\n", $markdown);
        $start = null;
        $headings = [
            'ismertető', 'ismertetés', 'leírás', 'történeti leírás',
            'a pakli története', 'a kártyapakli története', 'történelmi háttér',
            'a pakli története és ismertetése', 'történeti ismertető',
        ];

        foreach ($lines as $index => $line) {
            $heading = mb_strtolower(trim($line, " \t#*_:") , 'UTF-8');
            $heading = preg_replace('/\s+/u', ' ', $heading);
            if (in_array($heading, $headings, true)) {
                $start = $index + 1;
                break;
            }
        }
        // Never guess which metadata or notes are meant to be public descriptions.
        if ($start === null) return null;

        $text = implode("\n", array_slice($lines, $start));

        // Remove image embeds, leave all descriptive text and paragraphs.
        $text = preg_replace('/^\h*!\[[^\]]*\]\(.*\)\h*$/mu', '', $text);
        $text = preg_replace('/!\[[^\]]*\]\([^\n]*?\)/u', '', $text);

        // Convert Notion Markdown to plain text, as used by the current React detail view.
        $text = preg_replace('/^\h*#{1,6}\h+(.+)$/mu', '$1', $text);
        $text = preg_replace('/\*\*\*([^*\n]+)\*\*\*/u', '$1', $text);
        $text = preg_replace('/\*\*([^*\n]+)\*\*/u', '$1', $text);
        $text = preg_replace('/\*([^*\n]+)\*/u', '$1', $text);
        $text = preg_replace('/__([^_\n]+)__/u', '$1', $text);
        $text = preg_replace('/(?<![\p{L}\p{N}])_([^_\n]+)_(?![\p{L}\p{N}])/u', '$1', $text);
        $text = preg_replace('/^\h*-\h+/mu', '• ', $text);
        $text = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/u', '$1 ($2)', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    private function log($report, string $status, string $id, string $path, string $message): void
    {
        fwrite($report, implode("\t", [$status, $id, $path, str_replace(["\r", "\n"], ' ', $message)])."\n");
    }
}
