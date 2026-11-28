<?php

namespace App\Services\Legal;

use App\Models\ConsentEvidence;
use App\Models\ConsentRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConsentLedger
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function append(array $record, array $evidence): ConsentRecord
    {
        return DB::transaction(function () use ($record, $evidence): ConsentRecord {
            $head = DB::table('consent_chain_heads')->where('id', 1)->lockForUpdate()->first();
            if (! $head) {
                DB::table('consent_chain_heads')->insert([
                    'id' => 1,
                    'last_record_id' => null,
                    'last_hash' => self::GENESIS_HASH,
                    'records_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $head = DB::table('consent_chain_heads')->where('id', 1)->lockForUpdate()->first();
            }

            $evidence = $this->normalizeEvidence($evidence);
            $fields = [
                'uuid' => (string) Str::uuid(),
                'user_id' => isset($record['user_id']) ? (int) $record['user_id'] : null,
                'subject_ref' => $record['subject_ref'] ?? null,
                'kind' => (string) $record['kind'],
                'action' => (string) $record['action'],
                'legal_document_id' => isset($record['legal_document_id']) ? (int) $record['legal_document_id'] : null,
                'document_version' => $record['document_version'] ?? null,
                'document_sha256' => $record['document_sha256'] ?? null,
                'choices' => $record['choices'] ?? null,
                'method' => (string) $record['method'],
                'source' => (string) $record['source'],
                'occurred_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP'),
                'evidence_sha256' => $this->evidenceDigest($evidence),
                'prev_hash' => (string) $head->last_hash,
            ];
            $fields['record_hash'] = $this->hashFields($fields, $this->key());

            $created = ConsentRecord::create($fields);

            ConsentEvidence::create([
                'consent_record_id' => $created->id,
                'ip_address' => $evidence['ip_address'],
                'user_agent' => $evidence['user_agent'],
                'email_hmac' => $evidence['email_hmac'],
                'created_at' => CarbonImmutable::now('UTC'),
            ]);

            DB::table('consent_chain_heads')->where('id', 1)->update([
                'last_record_id' => $created->id,
                'last_hash' => $fields['record_hash'],
                'records_count' => DB::raw('records_count + 1'),
                'updated_at' => now(),
            ]);

            return $created;
        });
    }

    public function emailHmac(?string $email): ?string
    {
        return $this->emailHmacs($email)[0] ?? null;
    }

    public function emailHmacs(?string $email): array
    {
        $email = $email === null ? '' : mb_strtolower(trim($email));
        if ($email === '') {
            return [];
        }

        return array_map(fn (string $key) => hash_hmac('sha256', 'email|'.$email, $key), $this->keys());
    }

    public function subjectRef(string $anonymousId): string
    {
        return hash_hmac('sha256', 'subject|'.$anonymousId, $this->key());
    }

    public function verifyRecord(ConsentRecord $record, ?string $expectedPrevHash = null, ?bool $userExists = null): array
    {
        $raw = $this->rawFields($record);
        $hashOk = false;
        foreach ($this->keys() as $key) {
            if (hash_equals((string) $record->record_hash, $this->hashFields($raw, $key))) {
                $hashOk = true;
                break;
            }
        }
        $linkOk = $expectedPrevHash === null || hash_equals($expectedPrevHash, (string) $record->prev_hash);

        $evidence = $record->relationLoaded('evidence') ? $record->evidence : $record->evidence()->first();
        if ($evidence) {
            $digest = $this->evidenceDigest([
                'ip_address' => $evidence->ip_address,
                'user_agent' => $evidence->user_agent,
                'email_hmac' => $evidence->email_hmac,
            ]);
            $evidenceStatus = hash_equals((string) $record->evidence_sha256, $digest) ? 'ok' : 'altered';
        } else {
            $evidenceStatus = $this->evidenceMayBePruned($record, $userExists) ? 'pruned' : 'missing';
        }

        return [
            'hash_ok' => $hashOk,
            'link_ok' => $linkOk,
            'evidence' => $evidenceStatus,
            'valid' => $hashOk && $linkOk && in_array($evidenceStatus, ['ok', 'pruned'], true),
        ];
    }

    public function verifyChain(): array
    {
        $expected = self::GENESIS_HASH;
        $checked = 0;
        $pruned = 0;
        $firstProblem = null;
        $lastCheckedId = 0;
        $head = null;
        $headOk = false;

        for ($round = 0; $round < 5; $round++) {
            ConsentRecord::query()
                ->with('evidence')
                ->where('id', '>', $lastCheckedId)
                ->orderBy('id')
                ->chunkById(500, function ($records) use (&$expected, &$checked, &$pruned, &$firstProblem, &$lastCheckedId) {
                    $userIds = $records->filter(fn ($record) => $record->evidence === null && $record->user_id !== null)
                        ->pluck('user_id')->unique()->values();
                    $existing = $userIds->isEmpty()
                        ? []
                        : DB::table('users')->whereIn('id', $userIds)->pluck('id')->map(fn ($id) => (int) $id)->flip()->all();

                    foreach ($records as $record) {
                        $userExists = $record->user_id === null ? null : isset($existing[(int) $record->user_id]);
                        $result = $this->verifyRecord($record, $expected, $userExists);
                        $checked++;
                        $lastCheckedId = (int) $record->id;
                        if ($result['evidence'] === 'pruned') {
                            $pruned++;
                        }
                        if (! $result['valid'] && $firstProblem === null) {
                            $firstProblem = [
                                'record_id' => (int) $record->id,
                                'uuid' => $record->uuid,
                                'reason' => match (true) {
                                    ! $result['hash_ok'] => 'record_altered',
                                    ! $result['link_ok'] => 'chain_broken',
                                    $result['evidence'] === 'missing' => 'evidence_missing',
                                    default => 'evidence_altered',
                                },
                            ];
                        }
                        $expected = (string) $record->record_hash;
                    }
                });

            $head = DB::table('consent_chain_heads')->where('id', 1)->first();
            $headOk = $head === null
                ? $checked === 0
                : (int) $head->records_count === $checked && hash_equals((string) $head->last_hash, $expected);

            if ($headOk || $firstProblem !== null || ! ConsentRecord::query()->where('id', '>', $lastCheckedId)->exists()) {
                break;
            }
        }

        if ($firstProblem === null && ! $headOk) {
            $firstProblem = ['record_id' => null, 'uuid' => null, 'reason' => 'records_missing_at_end'];
        }

        return [
            'valid' => $firstProblem === null,
            'checked' => $checked,
            'evidence_pruned' => $pruned,
            'head_records' => $head ? (int) $head->records_count : 0,
            'first_problem' => $firstProblem,
            'dedicated_key' => filled(config('legal.ledger_key')),
            'verified_at' => now()->toIso8601String(),
        ];
    }

    private function evidenceMayBePruned(ConsentRecord $record, ?bool $userExists): bool
    {
        $occurredAt = CarbonImmutable::parse((string) $record->getRawOriginal('occurred_at'))->utc();

        if ($record->user_id === null) {
            return $occurredAt->lt(CarbonImmutable::now('UTC')->subDays((int) config('legal.retention.guest_evidence_days', 730)));
        }

        $exists = $userExists ?? DB::table('users')->where('id', (int) $record->user_id)->exists();

        return ! $exists
            && $occurredAt->lt(CarbonImmutable::now('UTC')->subDays((int) config('legal.retention.former_user_evidence_days', 1825)));
    }

    private function rawFields(ConsentRecord $record): array
    {
        return [
            'uuid' => $record->uuid,
            'user_id' => $record->user_id === null ? null : (int) $record->user_id,
            'subject_ref' => $record->subject_ref,
            'kind' => $record->kind,
            'action' => $record->action,
            'legal_document_id' => $record->legal_document_id === null ? null : (int) $record->legal_document_id,
            'document_version' => $record->document_version,
            'document_sha256' => $record->document_sha256,
            'choices' => $record->choices,
            'method' => $record->method,
            'source' => $record->source,
            'occurred_at' => (string) $record->getRawOriginal('occurred_at'),
            'evidence_sha256' => $record->evidence_sha256,
            'prev_hash' => $record->prev_hash,
        ];
    }

    private function hashFields(array $fields, string $key): string
    {
        $payload = [
            'uuid' => (string) $fields['uuid'],
            'user_id' => $fields['user_id'] === null ? null : (int) $fields['user_id'],
            'subject_ref' => $fields['subject_ref'] === null ? null : (string) $fields['subject_ref'],
            'kind' => (string) $fields['kind'],
            'action' => (string) $fields['action'],
            'legal_document_id' => $fields['legal_document_id'] === null ? null : (int) $fields['legal_document_id'],
            'document_version' => $fields['document_version'] === null ? null : (string) $fields['document_version'],
            'document_sha256' => $fields['document_sha256'] === null ? null : (string) $fields['document_sha256'],
            'choices' => $this->sortRecursive($fields['choices']),
            'method' => (string) $fields['method'],
            'source' => (string) $fields['source'],
            'occurred_at' => CarbonImmutable::parse((string) $fields['occurred_at'])->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'evidence_sha256' => (string) $fields['evidence_sha256'],
            'prev_hash' => (string) $fields['prev_hash'],
        ];

        return hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $key);
    }

    private function normalizeEvidence(array $evidence): array
    {
        $ip = isset($evidence['ip_address']) ? $this->cleanText((string) $evidence['ip_address'], 45) : null;
        $agent = isset($evidence['user_agent']) ? $this->cleanText((string) $evidence['user_agent'], 255) : null;

        return [
            'ip_address' => $ip === '' ? null : $ip,
            'user_agent' => $agent === '' ? null : $agent,
            'email_hmac' => $evidence['email_hmac'] ?? null,
        ];
    }

    private function cleanText(string $value, int $length): string
    {
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, $length, 'UTF-8');
    }

    private function evidenceDigest(array $evidence): string
    {
        return hash('sha256', json_encode([
            'ip_address' => $evidence['ip_address'] ?? null,
            'user_agent' => $evidence['user_agent'] ?? null,
            'email_hmac' => $evidence['email_hmac'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function sortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->sortRecursive($item), $value);
        }

        ksort($value);

        return array_map(fn ($item) => $this->sortRecursive($item), $value);
    }

    private function key(): string
    {
        return $this->keys()[0];
    }

    private function keys(): array
    {
        $keys = [];
        $dedicated = config('legal.ledger_key');
        if (is_string($dedicated) && $dedicated !== '') {
            $keys[] = $dedicated;
        }

        foreach ((array) config('legal.previous_ledger_keys', []) as $previous) {
            if (is_string($previous) && $previous !== '') {
                $keys[] = $previous;
            }
        }

        foreach (array_merge([config('app.key')], (array) config('app.previous_keys', [])) as $appKey) {
            if (is_string($appKey) && $appKey !== '') {
                $keys[] = hash('sha256', 'charbook-consent-ledger|'.$appKey);
            }
        }

        return array_values(array_unique($keys));
    }
}
