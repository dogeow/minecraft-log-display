<?php

namespace App\Console\Commands;

use App\Services\MinecraftLogCursor;
use App\Services\MinecraftLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProcessMinecraftLogs extends Command
{
    protected $signature = 'minecraft:process-logs';

    protected $description = '处理 Minecraft 服务器日志';

    public function __construct(private readonly MinecraftLogService $logService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        try {
            return Cache::lock(MinecraftLogCursor::LOCK_KEY, 3600)->get(
                fn () => $this->processFile(rtrim(config('minecraft.log_path'), '/').'/latest.log'),
            ) ?: self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('处理日志出错: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function processFile(string $path): int
    {
        if (! is_file($path)) {
            $this->warn('日志文件不存在: '.$path);

            return self::SUCCESS;
        }

        $saved = Cache::get(MinecraftLogCursor::CACHE_KEY);
        $cursor = null;
        try {
            MinecraftLogCursor::readLatest($path, $saved, $cursor,
                fn (string $line, array &$pending) => $this->logService->ingestLine($line, 'latest.log', $pending),
            );
        } finally {
            if ($cursor !== null && $cursor !== $saved) {
                MinecraftLogCursor::save($cursor);
            }
        }

        return self::SUCCESS;
    }
}
