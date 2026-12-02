<?php

namespace App\Console\Commands;

use App\Services\MinecraftLogCursor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class TrimMinecraftLogCache extends Command
{
    protected $signature = 'minecraft:set-cache {value : 要设置的缓存值}';

    protected $description = '设置 latest.log 已处理的行数';

    public function handle(): int
    {
        $value = filter_var($this->argument('value'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($value === false) {
            $this->error('已处理行数必须是非负整数');

            return self::FAILURE;
        }

        $saved = Cache::lock(MinecraftLogCursor::LOCK_KEY, 60)->get(
            fn () => Cache::forever(MinecraftLogCursor::CACHE_KEY, $value),
        );
        if (! $saved) {
            $this->error('无法更新进度，请确认日志处理已结束并检查缓存连接');

            return self::FAILURE;
        }

        $this->info("已将日志进度设为第 {$value} 行");

        return self::SUCCESS;
    }
}
