<?php

namespace App\Services\Downloads;

use App\Models\Book;
use App\Models\Chapter;
use App\Models\ManualEntitlement;
use App\Models\OfflineDevice;
use App\Models\OfflineLicense;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\Reading\ChapterText;
use App\Services\UnlockService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class OfflineDownloads
{
    public const FORMAT = 'offline';

    public const PACKAGE_VERSION = 1;

    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const CLOCK_TOLERANCE_MINUTES = 5;

    public function __construct(
        private readonly WorkDownloads $downloads,
        private readonly WorkDownloadBuilder $builder,
        private readonly ChapterText $chapterText,
        private readonly UnlockService $unlocks,
    ) {}

    public function download(User $user, Book $book, array $device): array
    {
        if ($this->expiresAt($user) === null) {
            throw $this->planRequired();
        }

        $source = $this->source($user, $book);
        $hash = OfflineDevice::hashFor($device['id']);
        $this->assertWithinLimits($user, $this->deviceByHash($user, $hash), $book);

        $sections = $this->sections($book, $source);
        if ($sections === []) {
            throw new DownloadRejected('nothing_to_download', 422, 'Esta obra no tiene texto que se pueda leer sin conexión.');
        }

        $chars = array_sum(array_map(fn (array $section) => mb_strlen($section['body']) + mb_strlen($section['title']), $sections));
        if ($chars > (int) config('downloads.max_chars')) {
            throw new DownloadRejected('too_long', 422, 'La obra es demasiado extensa para descargarse.');
        }

        $fingerprint = $this->downloads->fingerprint($user, $book, self::FORMAT, $source);

        $license = Cache::lock("offline-downloads:{$user->id}", 15)->block(10, function () use ($user, $book, $device, $hash, $fingerprint) {
            $expiresAt = $this->expiresAt($user);
            if ($expiresAt === null) {
                throw $this->planRequired();
            }

            $current = $this->deviceByHash($user, $hash);
            $this->assertWithinLimits($user, $current, $book);

            return DB::transaction(function () use ($user, $book, $device, $hash, $fingerprint, $expiresAt, $current) {
                $deviceValues = [
                    'name' => $this->deviceName($device['name'] ?? null, $device['platform']),
                    'platform' => $device['platform'],
                    'last_seen_at' => now(),
                    'revoked_at' => null,
                ];
                if ($current) {
                    $current->forceFill($deviceValues)->save();
                } else {
                    $current = OfflineDevice::forceCreate($deviceValues + [
                        'user_id' => $user->id,
                        'device_hash' => $hash,
                    ]);
                }

                $licenseValues = [
                    'user_id' => $user->id,
                    'fingerprint' => $fingerprint,
                    'issued_at' => now(),
                    'expires_at' => $expiresAt,
                    'revoked_at' => null,
                    'revoke_reason' => null,
                ];
                $license = OfflineLicense::query()
                    ->where('offline_device_id', $current->id)
                    ->where('book_id', $book->id)
                    ->first();
                if ($license) {
                    $license->forceFill($licenseValues)->save();

                    return $license;
                }

                return OfflineLicense::forceCreate($licenseValues + [
                    'offline_device_id' => $current->id,
                    'book_id' => $book->id,
                    'mark_code' => $this->newMarkCode(),
                ]);
            });
        });

        $book->loadMissing('author');

        return [
            'license' => $this->presentLicense($license),
            'package' => [
                'version' => self::PACKAGE_VERSION,
                'book' => [
                    'id' => (int) $book->id,
                    'slug' => $book->slug,
                    'title' => $book->title,
                    'author' => $book->author?->name,
                    'cover' => $book->cover,
                ],
                'mark' => DownloadMark::offline($user, $license->displayCode(), $license->issued_at)->line(),
                'sections' => $sections,
            ],
            'server_time' => now()->toIso8601String(),
        ];
    }

    public function sync(User $user, string $deviceId, array $items, array $reads): array
    {
        $response = [
            'server_time' => now()->toIso8601String(),
            'max_offline_days' => $this->maxDays(),
            'device_active' => false,
            'plan_active' => false,
            'items' => [],
            'reads_processed' => 0,
        ];

        $device = $this->deviceByHash($user, OfflineDevice::hashFor($deviceId));
        if (! $device || $device->revoked_at !== null) {
            $response['plan_active'] = Entitlements::can($user, 'downloads');

            return $response;
        }

        $device->forceFill(['last_seen_at' => now()])->save();
        $response['reads_processed'] = $this->recordReads($user, $device, $reads);

        $reported = [];
        foreach ($items as $item) {
            $reported[(int) $item['book_id']] = (string) ($item['fingerprint'] ?? '');
        }

        $expiresAt = $this->expiresAt($user);
        $licenses = OfflineLicense::query()
            ->where('offline_device_id', $device->id)
            ->active()
            ->with('book')
            ->get()
            ->keyBy(fn (OfflineLicense $license) => (int) $license->book_id);

        foreach ($licenses as $bookId => $license) {
            if (! array_key_exists($bookId, $reported)) {
                $this->revoke($license, 'missing_on_device');

                continue;
            }

            $response['items'][] = $this->refresh($user, $license, $reported[$bookId], $expiresAt);
        }

        foreach (array_keys($reported) as $bookId) {
            if (! $licenses->has($bookId)) {
                $response['items'][] = ['book_id' => $bookId, 'status' => 'revoked', 'reason' => 'not_licensed', 'expires_at' => null];
            }
        }

        $response['device_active'] = true;
        $response['plan_active'] = $expiresAt !== null;

        return $response;
    }

    public function remove(User $user, string $deviceId, int $bookId): void
    {
        $device = $this->deviceByHash($user, OfflineDevice::hashFor($deviceId));
        if (! $device) {
            return;
        }

        $license = OfflineLicense::query()
            ->where('offline_device_id', $device->id)
            ->where('book_id', $bookId)
            ->active()
            ->first();
        if ($license) {
            $this->revoke($license, 'removed_by_user');
        }
    }

    public function devices(User $user, ?string $currentDeviceId = null): array
    {
        $current = $currentDeviceId !== null ? OfflineDevice::hashFor($currentDeviceId) : null;

        return OfflineDevice::query()
            ->where('user_id', $user->id)
            ->active()
            ->where(function ($query) use ($current) {
                $query->whereHas('licenses', fn ($licenses) => $licenses->whereNull('revoked_at'));
                if ($current !== null) {
                    $query->orWhere('device_hash', $current);
                }
            })
            ->withCount(['licenses as downloads_count' => fn ($licenses) => $licenses->whereNull('revoked_at')])
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (OfflineDevice $device) => [
                'id' => (int) $device->id,
                'name' => $device->name,
                'platform' => $device->platform,
                'downloads' => (int) $device->downloads_count,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'current' => $current !== null && hash_equals($device->device_hash, $current),
            ])
            ->values()
            ->all();
    }

    public function removeDevice(User $user, int $deviceId): bool
    {
        $device = OfflineDevice::query()
            ->where('user_id', $user->id)
            ->whereKey($deviceId)
            ->active()
            ->first();
        if (! $device) {
            return false;
        }

        DB::transaction(function () use ($device) {
            $device->forceFill(['revoked_at' => now()])->save();
            OfflineLicense::query()
                ->where('offline_device_id', $device->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoke_reason' => 'device_removed', 'updated_at' => now()]);
        });

        return true;
    }

    public function limits(): array
    {
        return [
            'max_devices' => $this->maxDevices(),
            'max_books_per_device' => $this->maxBooks(),
            'max_offline_days' => $this->maxDays(),
        ];
    }

    public function expiresAt(User $user): ?CarbonInterface
    {
        if (! Entitlements::can($user, 'downloads')) {
            return null;
        }

        $cap = now()->addDays($this->maxDays());
        $ends = [];

        $subscriptions = Subscription::query()
            ->where('user_id', $user->id)
            ->canonicalActive()
            ->where('plan', 'premium_plus')
            ->get(['cancel_at_period_end', 'current_period_end']);
        foreach ($subscriptions as $subscription) {
            if (! $subscription->cancel_at_period_end) {
                return $cap;
            }
            $ends[] = $subscription->current_period_end;
        }

        $gift = ManualEntitlement::query()
            ->where('user_id', $user->id)
            ->currentlyActive()
            ->where('plan', 'premium_plus')
            ->orderByDesc('ends_at')
            ->first(['ends_at']);
        if ($gift) {
            $ends[] = $gift->ends_at;
        }

        $end = null;
        foreach ($ends as $candidate) {
            if ($candidate !== null && ($end === null || $candidate->gt($end))) {
                $end = $candidate;
            }
        }

        if ($end === null) {
            return null;
        }

        return $end->lt($cap) ? $end : $cap;
    }

    private function refresh(User $user, OfflineLicense $license, string $reportedFingerprint, ?CarbonInterface $expiresAt): array
    {
        if ($expiresAt === null) {
            $this->revoke($license, 'plan_ended');

            return $this->revokedItem($license, 'plan_ended');
        }

        try {
            $source = $license->book ? $this->downloads->eligibleSource($user, $license->book, 'epub') : null;
        } catch (DownloadRejected) {
            $source = null;
        }

        if ($source === null) {
            $this->revoke($license, 'unavailable');

            return $this->revokedItem($license, 'unavailable');
        }

        $license->forceFill(['expires_at' => $expiresAt])->save();
        $current = $this->downloads->fingerprint($user, $license->book, self::FORMAT, $source);

        return [
            'book_id' => (int) $license->book_id,
            'status' => hash_equals($current, $reportedFingerprint) ? 'active' : 'outdated',
            'reason' => null,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    private function recordReads(User $user, OfflineDevice $device, array $reads): int
    {
        $reads = array_slice($reads, 0, max(0, (int) config('downloads.offline.max_reads_per_sync')));
        if ($reads === []) {
            return 0;
        }

        $licenses = OfflineLicense::query()
            ->where('offline_device_id', $device->id)
            ->with('book')
            ->get()
            ->keyBy(fn (OfflineLicense $license) => (int) $license->book_id);
        $chapterIds = collect($reads)->pluck('chapter_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $chapters = Chapter::query()
            ->whereIn('id', $chapterIds)
            ->where('is_published', true)
            ->get()
            ->keyBy(fn (Chapter $chapter) => (int) $chapter->id);

        $latest = now()->addMinutes(self::CLOCK_TOLERANCE_MINUTES);
        $seen = [];

        foreach ($reads as $read) {
            $license = $licenses->get((int) $read['book_id']);
            $book = $license?->book;
            if (! $book) {
                continue;
            }

            $at = Carbon::parse($read['read_at']);
            if ($at->gt($latest)
                || $at->lt($license->created_at->copy()->subMinutes(self::CLOCK_TOLERANCE_MINUTES))
                || ($license->revoked_at && $at->gt($license->revoked_at))) {
                continue;
            }

            $chapterId = isset($read['chapter_id']) ? (int) $read['chapter_id'] : null;
            $key = $book->id.':'.($chapterId ?? 'w');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($chapterId !== null) {
                $chapter = $chapters->get($chapterId);
                if (! $chapter || (int) $chapter->book_id !== (int) $book->id) {
                    continue;
                }

                $access = $this->unlocks->chapterAccess($user, $book, $chapter);
                if ($access['access'] && $access['reason'] === 'subscription') {
                    $this->unlocks->recordSubscriptionRead($user, $book, $chapter, (int) $access['price']);
                }
            } elseif ($book->isPaidWork()) {
                $work = $this->unlocks->workAccess($user, $book);
                if ($work['reason'] === 'subscription') {
                    $this->unlocks->recordSubscriptionRead($user, $book, null, (int) $work['price']);
                }
            }
        }

        return count($reads);
    }

    private function source(User $user, Book $book): array
    {
        try {
            return $this->downloads->eligibleSource($user, $book, 'epub');
        } catch (DownloadRejected $e) {
            if ($e->reason === 'format_unavailable') {
                throw new DownloadRejected('format_unavailable', 422, 'Esta obra todavía no se puede leer sin conexión.');
            }

            throw $e;
        }
    }

    private function sections(Book $book, array $source): array
    {
        try {
            if ($source['kind'] === 'file') {
                return array_map(fn (array $section) => [
                    'chapter_id' => null,
                    'title' => $section['title'],
                    'body' => $section['body'],
                ], $this->builder->fileSections($book, $source['ext']));
            }

            return $this->chapterSections($book, $source['chapter_ids']);
        } catch (DownloadRejected $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            throw new DownloadRejected('source_unavailable', 503, 'No pudimos preparar esta obra ahora. Inténtalo de nuevo en unos minutos.');
        }
    }

    private function chapterSections(Book $book, array $chapterIds): array
    {
        $chapters = $book->chapters()
            ->whereIn('id', $chapterIds)
            ->where('is_published', true)
            ->orderBy('position')
            ->get();

        $sections = [];
        foreach ($chapters as $chapter) {
            $body = trim((string) $this->chapterText->readable($chapter));
            if ($body === '') {
                continue;
            }
            $title = trim((string) $chapter->title);
            $sections[] = [
                'chapter_id' => (int) $chapter->id,
                'title' => $title !== '' ? $title : 'Capítulo '.$chapter->number,
                'body' => $body,
            ];
        }

        return $sections;
    }

    private function assertWithinLimits(User $user, ?OfflineDevice $device, Book $book): void
    {
        $held = $device
            ? OfflineLicense::query()->where('offline_device_id', $device->id)->active()->pluck('book_id')->map(fn ($id) => (int) $id)
            : collect();

        if ($held->contains((int) $book->id)) {
            return;
        }

        $maxBooks = $this->maxBooks();
        if ($held->count() >= $maxBooks) {
            throw new DownloadRejected('book_limit', 409, "Llegaste al máximo de {$maxBooks} libros descargados en este dispositivo. Borra alguno para descargar otro.");
        }

        if ($held->isNotEmpty()) {
            return;
        }

        $others = OfflineDevice::query()
            ->where('user_id', $user->id)
            ->active()
            ->when($device, fn ($query) => $query->whereKeyNot($device->id))
            ->whereHas('licenses', fn ($licenses) => $licenses->whereNull('revoked_at'))
            ->count();
        $maxDevices = $this->maxDevices();
        if ($others >= $maxDevices) {
            throw new DownloadRejected('device_limit', 409, "Ya tienes descargas en {$maxDevices} dispositivos. Quita uno para descargar en este.");
        }
    }

    private function presentLicense(OfflineLicense $license): array
    {
        return [
            'book_id' => (int) $license->book_id,
            'fingerprint' => $license->fingerprint,
            'code' => $license->displayCode(),
            'issued_at' => $license->issued_at->toIso8601String(),
            'expires_at' => $license->expires_at->toIso8601String(),
        ];
    }

    private function revoke(OfflineLicense $license, string $reason): void
    {
        $license->forceFill(['revoked_at' => now(), 'revoke_reason' => $reason])->save();
    }

    private function revokedItem(OfflineLicense $license, string $reason): array
    {
        return ['book_id' => (int) $license->book_id, 'status' => 'revoked', 'reason' => $reason, 'expires_at' => null];
    }

    private function deviceByHash(User $user, string $hash): ?OfflineDevice
    {
        return OfflineDevice::query()->where('user_id', $user->id)->where('device_hash', $hash)->first();
    }

    private function deviceName(?string $name, string $platform): string
    {
        $clean = preg_replace('/\s+/u', ' ', preg_replace('/\p{C}+/u', ' ', (string) $name) ?? '') ?? '';
        $clean = trim($clean);

        if ($clean === '') {
            return $platform === 'ios' ? 'iPhone' : 'Android';
        }

        return mb_substr($clean, 0, 80);
    }

    private function newMarkCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 12; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (OfflineLicense::query()->where('mark_code', $code)->exists());

        return $code;
    }

    private function planRequired(): DownloadRejected
    {
        return new DownloadRejected('plan_required', 403, 'Las descargas sin conexión son exclusivas de Premium Plus.');
    }

    private function maxDevices(): int
    {
        return max(1, (int) config('downloads.offline.max_devices'));
    }

    private function maxBooks(): int
    {
        return max(1, (int) config('downloads.offline.max_books_per_device'));
    }

    private function maxDays(): int
    {
        return max(1, (int) config('downloads.offline.max_days'));
    }
}
