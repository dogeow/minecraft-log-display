<?php

namespace App\Console\Commands;

use App\Models\ChatMessage;
use App\Models\DailyStat;
use App\Models\Login;
use App\Models\LoginLocation;
use App\Models\User;
use App\Services\MinecraftLogCursor;
use App\Services\MinecraftLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Throwable;

class ImportHistoryLogs extends Command
{
    protected $signature = 'minecraft:import-history';

    protected $description = '导入历史日志文件';

    public function __construct(private readonly MinecraftLogService $logService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $directory = rtrim(config('minecraft.log_path'), '/');
        if (! is_dir($directory)) {
            $this->error('日志目录不存在: '.$directory);

            return self::FAILURE;
        }

        $files = collect(File::files($directory))
            ->filter(fn (SplFileInfo $file) => preg_match('/^\d{4}-\d{2}-\d{2}-\d+\.log$/', $file->getFilename()))
            ->sortBy(fn (SplFileInfo $file) => $file->getFilename(), SORT_NATURAL);
        $latest = $directory.'/latest.log';
        if ($files->isEmpty() && ! is_file($latest)) {
            $this->warn('未找到可导入的日志文件');

            return self::SUCCESS;
        }

        $reset = $this->confirm('是否清空现有数据重新导入？');
        try {
            $imported = Cache::lock(MinecraftLogCursor::LOCK_KEY, 3600)->get(function () use ($files, $latest, $reset) {
                $cursor = DB::transaction(function () use ($files, $latest, $reset) {
                    if ($reset) {
                        $this->clearData();
                    }

                    $pending = [];
                    foreach ($files as $file) {
                        $name = $file->getFilename();
                        $this->info('处理文件: '.$name);
                        foreach (File::lines($file->getPathname()) as $line) {
                            $this->logService->ingestLine($line, $name, $pending);
                        }
                    }

                    $cursor = null;
                    if (is_file($latest)) {
                        $saved = $reset ? null : Cache::get(MinecraftLogCursor::CACHE_KEY);
                        MinecraftLogCursor::readLatest($latest, $saved, $cursor,
                            fn (string $line, array &$pending) => $this->logService->ingestLine($line, 'latest.log', $pending),
                        );
                    }

                    return $cursor;
                });

                if ($cursor !== null) {
                    MinecraftLogCursor::save($cursor);
                } elseif ($reset) {
                    Cache::forget(MinecraftLogCursor::CACHE_KEY);
                }

                return true;
            });
        } catch (Throwable $e) {
            $this->error('导入过程出错: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $imported) {
            $this->error('另一个日志处理命令正在运行');

            return self::FAILURE;
        }

        $this->info('历史日志导入完成');

        return self::SUCCESS;
    }

    private function clearData(): void
    {
        LoginLocation::query()->delete();
        ChatMessage::query()->delete();
        DailyStat::query()->delete();
        Login::query()->delete();
        User::where('is_admin', false)->delete();
        User::where('is_admin', true)->update([
            'total_online_time' => 0,
            'is_online' => false,
            'is_scientist' => false,
            'last_login_at' => null,
            'last_logout_at' => null,
        ]);
    }
}
