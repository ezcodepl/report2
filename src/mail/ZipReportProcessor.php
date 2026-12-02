<?php

declare(strict_types=1);

namespace Raporty2\Mail;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;
use ZipArchive;

require_once __DIR__ . '/../db/importer.php';

/**
 * Wspolny procesor archiwow ZIP (w tym zagniezdzonych ZIP-w-ZIP) dla recznego uploadu
 * oraz automatycznego pobierania raportow z poczty IMAP.
 */
final class ZipReportProcessor
{
    /**
     * Przetwarza binarny plik ZIP (zapisany w $zipFilePath lub przekazany jako string),
     * rozpakowuje wszystkie zagniezdzone archiwa ZIP, zapisuje pliki HTML w /dane/RRRR-MM-DD/
     * oraz importuje je do bazy MySQL.
     *
     * @return array{imported: int, duplicates: int, errors: int}
     */
    public static function processZipBinary(string $zipBinary, string $originalArchiveName = 'raport.zip'): array
    {
        $tempBase = __DIR__ . '/../temp/';
        $daneDir = __DIR__ . '/../dane/';

        if (!is_dir($tempBase)) {
            @mkdir($tempBase, 0777, true);
        }
        if (!is_dir($daneDir)) {
            @mkdir($daneDir, 0777, true);
        }

        $jobDir = $tempBase . 'job_' . uniqid('', true) . '/';
        @mkdir($jobDir, 0777, true);

        $initialZip = $jobDir . 'source.zip';
        file_put_contents($initialZip, $zipBinary);

        try {
            return self::processZipInDirectory($initialZip, $jobDir, $daneDir);
        } finally {
            self::clearDirectory($jobDir);
            @rmdir($jobDir);
        }
    }

    /**
     * @return array{imported: int, duplicates: int, errors: int}
     */
    public static function processZipInDirectory(string $currentZipPath, string $workDir, string $daneDir): array
    {
        $zip = new ZipArchive();
        $extractionSuccess = false;

        while (file_exists($currentZipPath) && $zip->open($currentZipPath) === true) {
            @$zip->extractTo($workDir);
            $zip->close();
            @unlink($currentZipPath);
            $extractionSuccess = true;
            $currentZipPath = self::findNestedZip($workDir);
        }

        $imported = 0;
        $duplicates = 0;
        $errors = 0;

        if (!$extractionSuccess || !is_dir($workDir)) {
            return ['imported' => 0, 'duplicates' => 0, 'errors' => 1];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($workDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'html') {
                continue;
            }

            $originalName = $file->getFilename();
            $fileMTime = $file->getMTime();
            if ($fileMTime <= 0) {
                $fileMTime = time();
            }

            $exactTimestamp = date('Y-m-d_H-i-s', $fileMTime);
            $filename = self::prepareFinalFilename($originalName, $exactTimestamp);

            $dateFolder = date('Y-m-d', $fileMTime);
            $targetFolder = rtrim($daneDir, '/') . '/' . $dateFolder . '/';

            if (!is_dir($targetFolder)) {
                @mkdir($targetFolder, 0777, true);
            }

            $content = file_get_contents($file->getRealPath());
            if ($content === false) {
                $errors++;
                continue;
            }

            // Sprawdz czy identyczny plik (po sumie SHA-256) juz istnieje w katalogu z tego dnia
            $newHash = hash('sha256', $content);
            $isDuplicateFile = false;
            foreach (glob($targetFolder . '*.html') ?: [] as $existingHtml) {
                if (@hash_file('sha256', $existingHtml) === $newHash) {
                    $isDuplicateFile = true;
                    break;
                }
            }

            if ($isDuplicateFile) {
                $duplicates++;
                continue;
            }

            $finalPath = $targetFolder . $filename;
            file_put_contents($finalPath, $content);

            try {
                if (function_exists('raport2_import_report_file')) {
                    $res = raport2_import_report_file($finalPath, $originalName);
                    if (is_array($res) && (($res['status'] ?? '') === 'duplicate')) {
                        $duplicates++;
                    } else {
                        $imported++;
                    }
                } else {
                    $imported++;
                }
            } catch (Throwable $e) {
                error_log('Raporty 2.0 MySQL import error: ' . $e->getMessage());
                $imported++;
            }
        }

        return [
            'imported' => $imported,
            'duplicates' => $duplicates,
            'errors' => $errors,
        ];
    }

    public static function findNestedZip(string $dir): string
    {
        if (!is_dir($dir)) {
            return '';
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'zip') {
                return $file->getRealPath();
            }
        }
        return '';
    }

    public static function clearDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $fileinfo) {
            $realPath = $fileinfo->getRealPath();
            if ($fileinfo->isDir()) {
                @rmdir($realPath);
            } else {
                @unlink($realPath);
            }
        }
    }

    public static function prepareFinalFilename(string $filename, string $exactTimestamp): string
    {
        $filename = preg_replace('/^SP[^A-Za-z0-9]*Koszalin[^A-Za-z0-9]*/i', '', $filename) ?? $filename;
        $filename = str_ireplace(['SP_Koszalin_-_', 'SP Koszalin - '], '', $filename);
        $filename = preg_replace('/\d{4}-\d{2}-\d{2}/', '', $filename) ?? $filename;

        $pathInfo = pathinfo($filename);
        $justName = $pathInfo['filename'] ?? 'raport';

        $krzakiMap = [
            'Uytkownicy'   => 'Uzytkownicy',
            'uytkownicy'   => 'uzytkownicy',
            'PoZczenia'    => 'Polaczenia',
            'poZczenia'    => 'polaczenia',
            'wychodzZce'   => 'wychodzace',
            'bdnymi'       => 'bednymi',
            'prsbami'      => 'probami',
            'wewntrznych'  => 'wewnętrznych',
            'hostsw'       => 'hostow',
        ];
        foreach ($krzakiMap as $search => $replace) {
            $justName = str_replace($search, $replace, $justName);
        }

        $justName = str_replace(['ł', 'Ł'], '', $justName);

        $plMap = [
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ż' => 'z', 'ź' => 'z',
            'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ż' => 'Z', 'Ź' => 'Z',
        ];
        $justName = strtr($justName, $plMap);
        $justName = str_replace(' ', '_', $justName);
        $justName = preg_replace('/[^A-Za-z0-9_\-]/', '', $justName) ?? $justName;
        $justName = preg_replace('/_+/', '_', $justName) ?? $justName;
        $justName = trim($justName, '_-');

        if ($justName === '') {
            $justName = 'raport_logsign';
        }

        return $justName . '_' . $exactTimestamp . '.html';
    }
}
