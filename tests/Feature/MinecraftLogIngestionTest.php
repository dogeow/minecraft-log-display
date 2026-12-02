<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\Login;
use App\Models\User;
use App\Services\MinecraftLogCursor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MinecraftLogIngestionTest extends TestCase
{
    use RefreshDatabase;

    private const UUID = '11111111-1111-1111-1111-111111111111';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/minecraft-logs-'.Str::uuid();
        File::makeDirectory($this->directory);
        config(['minecraft.log_path' => $this->directory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_live_log_keeps_login_context_between_runs_and_waits_for_complete_lines(): void
    {
        $file = $this->directory.'/latest.log';
        File::put($file, '[12:00:00] [User Authenticator #1/INFO]: UUID of player Alex is '.self::UUID."\n");
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertDatabaseCount('users', 0);

        File::append($file, "[12:00:01] [Craft Scheduler Thread - 1 - AuthMe/INFO]: [AuthMe] Alex logged in\n");
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertDatabaseHas('users', ['username' => 'Alex', 'uuid' => self::UUID, 'is_online' => true]);

        File::append($file, '[12:00:02] [Server thread/INFO]: Alex[/[2001:db8::1]:50000] logged in with entity id 15 at ([world]1, 64, 3)');
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertDatabaseCount('login_locations', 0);

        File::append($file, "\n[12:00:05] [Server thread/INFO]: Alex left the game\n");
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertDatabaseHas('login_locations', ['ip' => '2001:db8::1', 'entity_id' => 15]);
        $this->assertDatabaseCount('logins', 1);
        $this->assertDatabaseHas('logins', ['duration' => 4]);
        $this->assertDatabaseHas('daily_stats', ['online_time' => 4]);
    }

    public function test_live_reader_upgrades_legacy_line_number_and_handles_rotated_or_rewritten_files(): void
    {
        $file = $this->directory.'/latest.log';
        File::put($file, "already processed\n".$this->chatLine('first'));
        Cache::put(MinecraftLogCursor::CACHE_KEY, '1');
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertSame(File::size($file), Cache::get(MinecraftLogCursor::CACHE_KEY)['offset']);

        File::move($file, $this->directory.'/old.log');
        File::put($file, $this->chatLine('after rotation')."padding to exceed the earlier size\n");
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        File::put($file, $this->chatLine('after rewrite').str_repeat('padding', 24)."\n");
        $this->artisan('minecraft:process-logs')->assertSuccessful();

        $this->assertSame(['first', 'after rotation', 'after rewrite'], ChatMessage::orderBy('id')->pluck('content')->all());
        $this->assertDatabaseHas('users', ['username' => 'Alex', 'uuid' => null]);

        File::append($file, '[12:00:12] [User Authenticator #1/INFO]: UUID of player Alex is '.self::UUID."\n"
            ."[12:00:13] [Craft Scheduler Thread - 1 - AuthMe/INFO]: [AuthMe] Alex logged in\n");
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', ['username' => 'Alex', 'uuid' => self::UUID]);
    }

    public function test_live_reader_resumes_at_a_failed_write_without_replaying_successful_lines(): void
    {
        $fail = true;
        ChatMessage::creating(function (ChatMessage $chat) use (&$fail) {
            if ($fail && $chat->content === 'retry') {
                throw new RuntimeException('test write failure');
            }
        });
        File::put($this->directory.'/latest.log', $this->chatLine('saved').$this->chatLine('retry'));

        $this->artisan('minecraft:process-logs')->assertFailed();
        $this->assertDatabaseCount('chat_messages', 1);
        $fail = false;
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertSame(['saved', 'retry'], ChatMessage::orderBy('id')->pluck('content')->all());
    }

    public function test_history_rebuild_preserves_admin_and_shares_latest_cursor(): void
    {
        $admin = new User(['username' => 'Admin']);
        $admin->is_admin = true;
        $admin->password = 'test-only-password';
        $admin->save();
        File::put($this->directory.'/2026-01-01-10.log', $this->chatLine('tenth'));
        File::put($this->directory.'/2026-01-01-2.log', $this->chatLine('second'));
        File::put($this->directory.'/latest.log', $this->chatLine('latest'));

        $this->artisan('minecraft:import-history')
            ->expectsConfirmation('是否清空现有数据重新导入？', 'yes')
            ->assertSuccessful();
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertSame(['second', 'tenth', 'latest'], ChatMessage::orderBy('id')->pluck('content')->all());
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'is_admin' => true, 'password' => $admin->password]);
    }

    public function test_history_failure_does_not_erase_existing_records(): void
    {
        File::put($this->directory.'/latest.log', $this->chatLine('existing'));
        $this->artisan('minecraft:process-logs')->assertSuccessful();
        ChatMessage::creating(fn () => throw new RuntimeException('test import failure'));

        $this->artisan('minecraft:import-history')
            ->expectsConfirmation('是否清空现有数据重新导入？', 'yes')
            ->assertFailed();
        $this->assertDatabaseHas('chat_messages', ['content' => 'existing']);
    }

    public function test_quick_reconnect_after_same_second_logout_creates_a_new_session(): void
    {
        File::put($this->directory.'/latest.log', implode("\n", [
            '[12:00:00] [Craft Scheduler Thread - 1 - AuthMe/INFO]: [AuthMe] Alex logged in',
            '[12:00:00] [Server thread/INFO]: Alex left the game',
            '[12:00:20] [Craft Scheduler Thread - 1 - AuthMe/INFO]: [AuthMe] Alex logged in',
            '',
        ]));

        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertSame([0, null], Login::orderBy('id')->pluck('duration')->all());
        $this->assertDatabaseHas('users', ['username' => 'Alex', 'is_online' => true]);
    }

    public function test_a_previous_username_does_not_block_log_ingestion(): void
    {
        User::create(['username' => 'OldAlex', 'uuid' => self::UUID]);
        File::put($this->directory.'/latest.log', implode("\n", [
            '[12:00:00] [User Authenticator #1/INFO]: UUID of player Alex is '.self::UUID,
            '[12:00:01] [Craft Scheduler Thread - 1 - AuthMe/INFO]: [AuthMe] Alex logged in',
            $this->chatLine('hello'),
        ]));

        $this->artisan('minecraft:process-logs')->assertSuccessful();
        $this->assertDatabaseHas('users', ['username' => 'OldAlex', 'uuid' => self::UUID]);
        $this->assertDatabaseHas('users', ['username' => 'Alex', 'is_online' => true]);
        $this->assertDatabaseHas('chat_messages', ['username' => 'Alex', 'content' => 'hello']);
    }

    private function chatLine(string $content): string
    {
        return "[12:00:10] [Async Chat Thread - #1/INFO]: [Not Secure] <Alex> {$content}\n";
    }
}
