<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\Login;
use App\Models\LoginLocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class MinecraftLogService
{
    private const MALICIOUS_USER_PATTERN = '/^Cornbread\d+$/';

    private const REGEX_DATE_FILE = '/^(\d{4}-\d{2}-\d{2})-\d+\.log$/';

    private const REGEX_LOG_TIME = '/(\d{2}:\d{2}:\d{2})/';

    private const REGEX_LOGIN_POSITION = '/^\[(.*?)\] \[Server thread\/INFO\]: (.*?)\[(.*?)\] logged in with entity id (\d+) at \(\[(.*?)\](.*?), (.*?), (.*?)\)/';

    private const REGEX_UUID = '/^\[(.*?)\] \[User Authenticator.*?\]: UUID of player (.*?) is ([0-9a-f-]+)/';

    private const REGEX_LOGIN = '/^\[(.*?)\] \[Craft Scheduler Thread.*?AuthMe\/INFO\]: \[AuthMe\] (.*?) logged in/';

    private const REGEX_LOGOUT = '/^\[(.*?)\] \[Server thread\/INFO\]: (.*?) left the game/';

    private const REGEX_CHAT = '/^\[(.*?)\] \[Async Chat Thread.*?\/INFO\]: \[Not Secure\] <(.*?)> (.*)/';

    private const REGEX_SCIENTIST = '/^\[(.*?)\] \[Server thread\/WARN\]: (.*?) moved wrongly!/';

    public function ingestLine(string $line, string $file, array &$pending): void
    {
        $line = rtrim($line, "\r\n");
        if (preg_match(self::REGEX_UUID, $line, $matches)) {
            $username = $matches[2];
            if (! $this->isMaliciousUser($username)) {
                unset($pending[$username]['login_id']);
                $pending[$username]['uuid'] = $matches[3];
            }
        } elseif ($position = $this->parseLoginPosition($line)) {
            $username = $position['username'];
            if ($this->isMaliciousUser($username)) {
                return;
            }

            $login = isset($pending[$username]['login_id']) ? Login::find($pending[$username]['login_id']) : null;
            if ($login) {
                $this->createLoginLocation($login, $position);
                unset($pending[$username]);
            } else {
                $pending[$username]['position'] = $position;
            }
        } elseif (preg_match(self::REGEX_LOGIN, $line, $matches)) {
            $username = $matches[2];
            $position = $pending[$username]['position'] ?? null;
            $login = $this->handleLogin(
                $username,
                $pending[$username]['uuid'] ?? null,
                $this->parseTimestamp($matches[1], $file),
                $position,
            );

            if ($login) {
                unset($pending[$username]);
                if ($position === null) {
                    $pending[$username] = ['login_id' => $login->id];
                }
            }
        } elseif (preg_match(self::REGEX_LOGOUT, $line, $matches)) {
            $this->handleLogout($matches[2], $this->parseTimestamp($matches[1], $file));
            unset($pending[$matches[2]]);
        } elseif (preg_match(self::REGEX_CHAT, $line, $matches)) {
            $this->handleChatMessage($matches[2], $matches[3], $this->parseTimestamp($matches[1], $file));
        } elseif (preg_match(self::REGEX_SCIENTIST, $line, $matches)) {
            User::where('username', $matches[2])->where('is_scientist', false)->update(['is_scientist' => true]);
        }
    }

    /**
     * 检查用户名是否为恶意用户.
     *
     * 匹配 ^Cornbread\d+$ 模式，跳过所有操作。
     */
    public function isMaliciousUser(string $username): bool
    {
        return (bool) preg_match(self::MALICIOUS_USER_PATTERN, $username);
    }

    /**
     * 处理用户登录事件.
     *
     * 创建 Login 记录并写入已有的登录位置信息。
     * 更新用户在线状态和最后登录时间。跳过恶意用户和 1 分钟内重复登录。
     */
    public function handleLogin(string $username, ?string $uuid, Carbon $timestamp, ?array $position = null): ?Login
    {
        if ($this->isMaliciousUser($username)) {
            return null;
        }

        return DB::transaction(function () use ($username, $uuid, $timestamp, $position) {
            $user = User::firstOrCreate(['username' => $username]);
            // A renamed player can share a UUID with a historical username.
            if ($user->uuid === null && $uuid !== null && ! User::where('uuid', $uuid)->exists()) {
                $user->update(['uuid' => $uuid]);
            }

            $lastLogin = $user->logins()->latest('login_at')->orderByDesc('id')->first();
            // AuthMe can log the same event twice. A completed short session can be followed by a real login.
            if ($lastLogin?->login_at && (
                $timestamp->lte($lastLogin->login_at)
                || ($lastLogin->logout_at === null && $lastLogin->login_at->diffInSeconds($timestamp) <= 60)
                || ($lastLogin->logout_at && $timestamp->lt($lastLogin->logout_at))
            )) {
                return null;
            }

            $login = $user->logins()->create(['login_at' => $timestamp, 'created_at' => $timestamp]);
            if ($position !== null) {
                $this->createLoginLocation($login, $position);
            }

            $user->update(['is_online' => true, 'last_login_at' => $timestamp]);

            return $login;
        });
    }

    /**
     * 处理用户登出事件.
     *
     * 找到当前用户的未登出登录记录，计算在线时长并更新，
     * 累加用户总在线时间和每日统计。跳过恶意用户。
     */
    public function handleLogout(string $username, Carbon $timestamp): void
    {
        if ($this->isMaliciousUser($username)) {
            return;
        }

        DB::transaction(function () use ($username, $timestamp) {
            $user = User::where('username', $username)->lockForUpdate()->first();
            $login = $user?->logins()->whereNotNull('login_at')->latest('login_at')->orderByDesc('id')->first();

            if (! $login || $login->logout_at !== null || $timestamp->lt($login->login_at)) {
                return;
            }

            $duration = (int) $login->login_at->diffInSeconds($timestamp);
            $login->update(['logout_at' => $timestamp, 'duration' => $duration]);
            $user->update([
                'is_online' => false,
                'last_logout_at' => $timestamp,
                'total_online_time' => max(0, $user->total_online_time + $duration),
            ]);
            $this->updateDailyStats($user, $login, $duration);
        });
    }

    /**
     * 更新用户每日在线时长统计.
     *
     * 根据登录日期创建或更新 DailyStat 记录，累加当天在线秒数。
     */
    public function updateDailyStats(User $user, Login $login, int $duration): void
    {
        $date = $login->created_at->toDateString();
        $dailyStat = $user->dailyStats()->firstOrCreate(
            ['date' => $date],
            ['online_time' => 0],
        );
        $dailyStat->increment('online_time', $duration);
    }

    public function createLoginLocation(Login $login, array $position): void
    {
        LoginLocation::firstOrCreate(['login_id' => $login->id], [
            'user_id' => $login->user_id,
            'world' => $position['world'],
            'x' => (float) $position['x'],
            'y' => (float) $position['y'],
            'z' => (float) $position['z'],
            'entity_id' => $position['entity_id'],
            'ip' => $position['ip'],
        ]);
    }

    /**
     * 处理聊天消息.
     *
     * 创建 ChatMessage 记录。跳过恶意用户，自动创建关联用户。
     */
    public function handleChatMessage(string $username, string $content, Carbon $timestamp): ?ChatMessage
    {
        if ($this->isMaliciousUser($username)) {
            return null;
        }

        return DB::transaction(function () use ($username, $content, $timestamp) {
            $user = User::firstOrCreate(['username' => $username]);

            return ChatMessage::create([
                'user_id' => $user->id,
                'username' => $username,
                'content' => $content,
                'sent_at' => $timestamp,
                'created_at' => $timestamp,
            ]);
        });
    }

    public function parseLoginPosition(string $line): ?array
    {
        if (! preg_match(self::REGEX_LOGIN_POSITION, $line, $matches)) {
            return null;
        }

        $address = ltrim($matches[3], '/');
        if (preg_match('/^\[([^\]]+)\]:\d+$/', $address, $ipv6)) {
            $address = $ipv6[1];
        } elseif (substr_count($address, ':') === 1) {
            $address = explode(':', $address, 2)[0];
        }

        return [
            'username' => $matches[2],
            'ip' => $address,
            'world' => $matches[5],
            'x' => (float) $matches[6],
            'y' => (float) $matches[7],
            'z' => (float) $matches[8],
            'entity_id' => (int) $matches[4],
        ];
    }

    /**
     * 解析 Minecraft 日志行中的时间戳.
     *
     * 日期从文件名获取（latest.log 使用当天），时间从日志行 HH:MM:SS 提取。
     */
    public function parseTimestamp(string $timeString, string $currentFile): Carbon
    {
        $date = $currentFile === 'latest.log'
            ? now()->toDateString()
            : $this->extractDateFromFile($currentFile);

        if (! preg_match(self::REGEX_LOG_TIME, $timeString, $m)) {
            throw new \Exception('无法从日志行解析时间: '.$timeString);
        }

        return Carbon::createFromFormat('Y-m-d H:i:s', $date.' '.$m[1]);
    }

    /**
     * 从日志文件名提取日期部分.
     *
     * 匹配 YYYY-MM-DD-N.log 格式，返回 YYYY-MM-DD。
     */
    private function extractDateFromFile(string $currentFile): string
    {
        if (! preg_match(self::REGEX_DATE_FILE, $currentFile, $m)) {
            throw new \Exception('无法从文件名解析日期: '.$currentFile);
        }

        return $m[1];
    }
}
