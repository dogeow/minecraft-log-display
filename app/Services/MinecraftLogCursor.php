<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

class MinecraftLogCursor
{
    // Older releases stored a line number under this key.
    public const CACHE_KEY = 'minecraft_log_last_line';

    public const LOCK_KEY = 'minecraft_log_ingestion';

    public static function readLatest(string $path, mixed $saved, ?array &$cursor, callable $ingest): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('无法打开日志文件: '.$path);
        }

        try {
            $stat = fstat($handle);
            if ($stat === false) {
                throw new RuntimeException('无法读取日志文件信息: '.$path);
            }

            $cursor = self::restore($handle, $path, $stat, $saved);
            if (fseek($handle, $cursor['offset']) !== 0) {
                throw new RuntimeException('无法定位日志读取进度: '.$path);
            }

            while ($cursor['offset'] < $stat['size']) {
                $line = fgets($handle);
                if ($line === false || ! str_ends_with($line, "\n") || ftell($handle) > $stat['size']) {
                    break;
                }

                $ingest($line, $cursor['pending']);
                self::advance($cursor, $handle, $line);
            }
        } finally {
            fclose($handle);
        }
    }

    private static function forFile(string $path, array $stat): array
    {
        return [
            'file' => [$path, $stat['dev'], $stat['ino']],
            'offset' => 0,
            'tail' => '',
            'pending' => [],
        ];
    }

    private static function restore($handle, string $path, array $stat, mixed $saved): array
    {
        $cursor = self::forFile($path, $stat);

        if (is_array($saved) && $saved['file'] === $cursor['file'] && $saved['offset'] <= $stat['size']) {
            $length = strlen($saved['tail']);
            if ($length === 0 || (
                fseek($handle, $saved['offset'] - $length) === 0
                && fread($handle, $length) === $saved['tail']
            )) {
                return $saved;
            }

            rewind($handle);
        } elseif (is_numeric($saved)) {
            for ($number = 0; $number < (int) $saved; $number++) {
                $line = fgets($handle);
                if ($line === false || ! str_ends_with($line, "\n")) {
                    rewind($handle);

                    return $cursor;
                }

                self::advance($cursor, $handle, $line);
            }
        }

        return $cursor;
    }

    private static function advance(array &$cursor, $handle, string $line): void
    {
        $cursor['offset'] = ftell($handle);
        // Also detect rotations that truncate and refill the same file.
        $cursor['tail'] = substr($cursor['tail'].$line, -128);
    }

    public static function save(array $cursor): void
    {
        if (! Cache::forever(self::CACHE_KEY, $cursor)) {
            throw new RuntimeException('无法保存 Minecraft 日志读取进度');
        }
    }
}
