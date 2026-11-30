<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * php artisan thumbs:prune [--max=90000] [--days=45] [--apply]
 *
 * Хостинг має ліміт інодів (200 тис. файлів), а копії фото (public/thumbs, Front\ThumbController) створюються
 * при першому показі й ніколи не видаляються: 47 тис. оголошень × кілька фото × 3 ширини перевищують ліміт.
 * Команда видаляє копії, старші за --days днів, а якщо файлів усе одно більше за --max — найстаріші,
 * доки не лишиться 80% від --max. Видалені копії безпечно створюються знову при наступному показі.
 * Заодно прибирає порожні папки всередині public/thumbs і файлові сесії, старші за SESSION_LIFETIME.
 * Без --apply — лише показує, скільки буде видалено.
 */
class PruneThumbs extends Command
{
    protected $signature = 'thumbs:prune {--max=90000} {--days=45} {--apply}';

    protected $description = 'Прибрати старі копії фото (public/thumbs) і прострочені файлові сесії';

    public function handle()
    {
        $apply = (bool) $this->option('apply');
        $dir = public_path('thumbs');
        $files = [];
        if (is_dir($dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $files[$f->getPathname()] = $f->getMTime();
                }
            }
        }
        $total = count($files);
        asort($files);   // найстаріші спершу

        $days = max(1, (int) $this->option('days'));
        $cutoff = time() - $days * 86400;
        $max = max(1000, (int) $this->option('max'));
        $target = (int) ($max * 0.8);
        $delete = [];
        $left = $total;
        foreach ($files as $path => $mtime) {
            if ($mtime < $cutoff || ($total > $max && $left > $target)) {
                $delete[] = $path;
                $left--;
            } else {
                break;   // відсортовано за часом: далі лише новіші
            }
        }

        $this->info(sprintf('Копій фото: %d; до видалення: %d (старші за %d дн. або понад ліміт %d); лишиться: %d',
            $total, count($delete), $days, $max, $total - count($delete)));

        $sessions = $this->expiredSessions();
        $this->info('Прострочених файлових сесій: ' . count($sessions));

        if (!$apply) {
            $this->warn('Це попередній перегляд. Щоб видалити — з --apply.');
            return 0;
        }
        $thumbsRoot = realpath($dir);
        foreach ($delete as $path) {
            if ($thumbsRoot && strpos($path, $thumbsRoot . DIRECTORY_SEPARATOR) === 0) {
                @unlink($path);
            }
        }
        foreach ($sessions as $path) {
            @unlink($path);
        }
        $dirs = $thumbsRoot ? $this->removeEmptyDirs($thumbsRoot) : 0;
        $this->info(sprintf('Видалено копій: %d, сесій: %d, порожніх папок: %d', count($delete), count($sessions), $dirs));

        return 0;
    }

    protected function expiredSessions(): array
    {
        if (config('session.driver') !== 'file') {
            return [];
        }
        $path = (string) config('session.files');
        if ($path === '' || !is_dir($path)) {
            return [];
        }
        $cutoff = time() - max(1, (int) config('session.lifetime', 120)) * 60;
        $out = [];
        foreach (glob(rtrim($path, '/') . '/*') ?: [] as $file) {
            if (is_file($file) && basename($file) !== '.gitignore' && filemtime($file) < $cutoff) {
                $out[] = $file;
            }
        }

        return $out;
    }

    /** Порожні папки всередині $root, знизу вгору (сам $root лишається) */
    protected function removeEmptyDirs(string $root): int
    {
        $n = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isDir() && @rmdir($f->getPathname())) {
                $n++;
            }
        }

        return $n;
    }
}
