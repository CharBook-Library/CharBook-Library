<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command as ConsoleCommand;
use Tests\TestCase;

class QueueSchedulerReliabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_purge_rejects_negative_retention_before_deleting_recent_data(): void
    {
        $output = $this->assertInvalidRetention([
            '--read-days' => -1,
            '--unread-days' => -1,
        ], 'read-days');

        $this->assertStringNotContainsString('--unread-days', $output);
    }

    public function test_notification_purge_rejects_negative_read_days_without_deleting(): void
    {
        $this->assertInvalidRetention([
            '--read-days' => -1,
            '--unread-days' => 60,
        ], 'read-days');
    }

    public function test_notification_purge_rejects_negative_unread_days_without_deleting(): void
    {
        $this->assertInvalidRetention([
            '--read-days' => 30,
            '--unread-days' => -1,
        ], 'unread-days');
    }

    #[DataProvider('invalidRetentionValues')]
    public function test_notification_purge_rejects_other_non_positive_integer_values(
        string $option,
        mixed $value,
    ): void {
        $options = ['--read-days' => 30, '--unread-days' => 60];
        $options["--{$option}"] = $value;

        $this->assertInvalidRetention($options, $option);
    }

    public static function invalidRetentionValues(): array
    {
        return [
            'cero' => ['read-days', 0],
            'decimal' => ['read-days', '1.5'],
            'texto' => ['unread-days', 'treinta'],
            'cadena vacia' => ['read-days', ''],
            'solo espacios' => ['unread-days', '   '],
            'booleano true' => ['read-days', true],
            'booleano false' => ['unread-days', false],
            'notacion cientifica' => ['read-days', '1e2'],
            'signo positivo aislado' => ['unread-days', '+'],
            'signo negativo aislado' => ['read-days', '-'],
        ];
    }

    public function test_invalid_unread_days_cannot_partially_delete_with_valid_read_days(): void
    {
        $user = User::factory()->create();
        $oldRead = $this->notification($user, now()->subDays(90), now()->subDays(90));
        $oldUnread = $this->notification($user, now()->subDays(90));
        $deleteQueries = [];
        DB::listen(function ($query) use (&$deleteQueries): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'delete')) {
                $deleteQueries[] = $query->sql;
            }
        });

        $exitCode = Artisan::call('notifications:purge', [
            '--read-days' => 30,
            '--unread-days' => 'invalido',
        ]);

        $this->assertSame(ConsoleCommand::INVALID, $exitCode);
        $this->assertSame([], $deleteQueries);
        $this->assertSame(2, Notification::query()->whereKey([$oldRead->id, $oldUnread->id])->count());
    }

    public function test_notification_purge_with_valid_values_deletes_only_expired_records(): void
    {
        [$oldRead, $freshRead, $oldUnread, $freshUnread] = $this->retentionFixture();

        $exitCode = Artisan::call('notifications:purge', [
            '--read-days' => 30,
            '--unread-days' => 60,
        ]);

        $this->assertSame(ConsoleCommand::SUCCESS, $exitCode);
        $this->assertDatabaseMissing('notifications', ['id' => $oldRead->id]);
        $this->assertDatabaseMissing('notifications', ['id' => $oldUnread->id]);
        $this->assertDatabaseHas('notifications', ['id' => $freshRead->id]);
        $this->assertDatabaseHas('notifications', ['id' => $freshUnread->id]);
        $this->assertSame(2, Notification::query()->count());
    }

    public function test_notification_purge_dry_run_with_valid_values_preserves_all_records(): void
    {
        $this->retentionFixture();

        $exitCode = Artisan::call('notifications:purge', [
            '--read-days' => 30,
            '--unread-days' => 60,
            '--dry-run' => true,
        ]);

        $this->assertSame(ConsoleCommand::SUCCESS, $exitCode);
        $this->assertSame(4, Notification::query()->count());
        $this->assertStringContainsString('[DRY-RUN]', Artisan::output());
    }

    public function test_notification_purge_keeps_current_default_retention_values(): void
    {
        [$oldRead, $freshRead, $oldUnread, $freshUnread] = $this->retentionFixture();

        $exitCode = Artisan::call('notifications:purge');

        $this->assertSame(ConsoleCommand::SUCCESS, $exitCode);
        $this->assertDatabaseMissing('notifications', ['id' => $oldRead->id]);
        $this->assertDatabaseMissing('notifications', ['id' => $oldUnread->id]);
        $this->assertDatabaseHas('notifications', ['id' => $freshRead->id]);
        $this->assertDatabaseHas('notifications', ['id' => $freshUnread->id]);
        $this->assertSame(2, Notification::query()->count());
    }

    private function assertInvalidRetention(array $options, string $invalidOption): string
    {
        $user = User::factory()->create();
        $read = $this->notification($user, now(), now());
        $unread = $this->notification($user, now());
        $deleteQueries = [];
        DB::listen(function ($query) use (&$deleteQueries): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'delete')) {
                $deleteQueries[] = $query->sql;
            }
        });

        $exitCode = Artisan::call('notifications:purge', $options);

        $this->assertSame(ConsoleCommand::INVALID, $exitCode);
        $this->assertSame([], $deleteQueries);
        $this->assertSame(2, Notification::query()->whereKey([$read->id, $unread->id])->count());
        $this->assertStringContainsString("--{$invalidOption}", Artisan::output());

        return Artisan::output();
    }

    /** @return array{Notification,Notification,Notification,Notification} */
    private function retentionFixture(): array
    {
        $user = User::factory()->create();

        return [
            $this->notification($user, now()->subDays(31), now()->subDays(31)),
            $this->notification($user, now()->subDays(10), now()->subDays(10)),
            $this->notification($user, now()->subDays(61)),
            $this->notification($user, now()->subDays(10)),
        ];
    }

    private function notification(User $user, mixed $createdAt, mixed $readAt = null): Notification
    {
        return Notification::query()->forceCreate([
            'user_id' => $user->id,
            'category' => 'system',
            'type' => 'queue-audit',
            'title' => 'Notificación reciente',
            'read_at' => $readAt,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
