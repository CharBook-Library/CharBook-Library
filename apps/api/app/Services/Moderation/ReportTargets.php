<?php

namespace App\Services\Moderation;

use App\Models\ActivityComment;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;

class ReportTargets
{
    private const EXCERPT_MAX = 600;

    private const LABELS = [
        'book' => 'Obra',
        'work' => 'Obra',
        'chapter' => 'Capítulo',
        'comment' => 'Comentario',
        'activity_comment' => 'Comentario en Comunidad',
        'review' => 'Reseña',
        'user' => 'Usuario',
        'salon_post' => 'Publicación',
    ];

    /**
     * @param  iterable<Report>  $reports
     * @return array<int, array<string, mixed>>
     */
    public function summarize(iterable $reports): array
    {
        $reports = collect($reports);
        $models = [];

        foreach ($reports->groupBy(fn (Report $r) => $this->group($r->target_type)) as $group => $items) {
            $ids = $items->pluck('target_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $models[$group] = $this->load((string) $group, $ids);
        }

        $summaries = [];
        foreach ($reports as $report) {
            $group = $this->group($report->target_type);
            $model = $models[$group][(int) $report->target_id] ?? null;
            $summaries[$report->id] = $this->summary($report->target_type, (int) $report->target_id, $model);
        }

        return $summaries;
    }

    /** @return array<string, mixed> */
    public function summarizeOne(Report $report): array
    {
        return $this->summarize([$report])[$report->id];
    }

    private function group(string $type): string
    {
        return $type === 'work' ? 'book' : $type;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, mixed>
     */
    private function load(string $group, array $ids): array
    {
        $userColumns = 'user:id,name,username,avatar';

        $query = match ($group) {
            'book' => Book::withTrashed()->with(['creator:id,name,username,avatar', 'author:id,name']),
            'chapter' => Chapter::withTrashed()->with(['book' => fn ($q) => $q->withTrashed()->with('creator:id,name,username,avatar')]),
            'comment' => Comment::withTrashed()->with($userColumns),
            'review' => Review::query()->with([$userColumns, 'book' => fn ($q) => $q->withTrashed()]),
            'activity_comment' => ActivityComment::query()->with($userColumns),
            'user' => User::query()->select(['id', 'name', 'username', 'avatar']),
            default => null,
        };

        if ($query === null || $ids === []) {
            return [];
        }

        $found = $query->whereKey($ids)->get()->keyBy('id')->all();

        if ($group === 'comment') {
            $this->attachCommentables($found);
        }

        return $found;
    }

    /** @param  array<int, Comment>  $comments */
    private function attachCommentables(array $comments): void
    {
        $byType = collect($comments)->groupBy('commentable_type');

        $books = Book::withTrashed()
            ->whereKey($byType->get(Book::class, collect())->pluck('commentable_id')->unique()->all())
            ->get()->keyBy('id');
        $chapters = Chapter::withTrashed()->with(['book' => fn ($q) => $q->withTrashed()])
            ->whereKey($byType->get(Chapter::class, collect())->pluck('commentable_id')->unique()->all())
            ->get()->keyBy('id');

        foreach ($comments as $comment) {
            $place = match ($comment->commentable_type) {
                Book::class => $books->get($comment->commentable_id),
                Chapter::class => $chapters->get($comment->commentable_id),
                default => null,
            };
            $comment->setRelation('commentable', $place);
        }
    }

    /** @return array<string, mixed> */
    private function summary(string $type, int $id, mixed $model): array
    {
        $base = [
            'type' => $type,
            'id' => $id,
            'label' => self::LABELS[$type] ?? 'Contenido',
            'exists' => $model !== null,
            'deleted' => false,
            'title' => 'Contenido no encontrado',
            'excerpt' => null,
            'context' => null,
            'url' => null,
            'image' => null,
            'status' => $model === null ? 'No existe' : null,
            'rating' => null,
            'owner' => null,
            'can' => ['warn' => false, 'hide' => false, 'delete' => false],
        ];

        if ($model === null) {
            return $base;
        }

        $data = match (true) {
            $model instanceof Book => $this->book($model),
            $model instanceof Chapter => $this->chapter($model),
            $model instanceof Comment => $this->comment($model),
            $model instanceof Review => $this->review($model),
            $model instanceof ActivityComment => $this->activityComment($model),
            $model instanceof User => $this->user($model),
            default => [],
        };

        $summary = array_merge($base, $data);
        $alive = ! $summary['deleted'];

        $summary['can'] = [
            'warn' => $alive && $summary['owner'] !== null,
            'hide' => $alive && $type !== 'user',
            'delete' => $alive && $type !== 'user',
        ];

        return $summary;
    }

    private function book(Book $book): array
    {
        $deleted = $book->trashed();

        return [
            'deleted' => $deleted,
            'title' => (string) $book->title,
            'context' => $book->author?->name ? 'De '.$book->author->name : null,
            'url' => $deleted ? null : '/libro/'.$book->slug,
            'image' => $book->cover,
            'status' => match (true) {
                $deleted => 'Eliminada',
                (bool) $book->is_hidden => 'Oculta',
                ! $book->is_published => 'Sin publicar',
                default => 'Publicada',
            },
            'owner' => $this->person($book->creator),
        ];
    }

    private function chapter(Chapter $chapter): array
    {
        $book = $chapter->book;
        $deleted = $chapter->trashed() || ! $book || $book->trashed();
        $title = trim((string) $chapter->title) !== ''
            ? (string) $chapter->title
            : 'Capítulo '.$chapter->number;

        return [
            'deleted' => $deleted,
            'title' => $title,
            'context' => $book ? 'Capítulo '.$chapter->number.' de «'.$book->title.'»' : null,
            'url' => $deleted ? null : '/libro/'.$book->slug.'/capitulo/'.$chapter->number,
            'image' => $book?->cover,
            'status' => match (true) {
                $deleted => 'Eliminado',
                ! $chapter->is_published => 'Borrador',
                default => 'Publicado',
            },
            'owner' => $this->person($book?->creator),
        ];
    }

    private function comment(Comment $comment): array
    {
        $place = $comment->commentable;
        $deleted = $comment->trashed();
        $author = $comment->user;

        [$context, $url] = match (true) {
            $place instanceof Chapter && $place->book => [
                'En el capítulo '.$place->number.' de «'.$place->book->title.'»',
                $place->trashed() || $place->book->trashed() ? null : '/libro/'.$place->book->slug.'/capitulo/'.$place->number,
            ],
            $place instanceof Book => [
                'En «'.$place->title.'»',
                $place->trashed() ? null : '/libro/'.$place->slug,
            ],
            default => [null, null],
        };

        return [
            'deleted' => $deleted,
            'title' => $author ? 'Comentario de @'.$author->username : 'Comentario',
            'excerpt' => $this->excerpt($comment->body),
            'context' => $context,
            'url' => $deleted ? null : $url,
            'image' => $author?->avatar,
            'status' => $deleted ? 'Eliminado' : 'Visible',
            'owner' => $this->person($author),
        ];
    }

    private function review(Review $review): array
    {
        $book = $review->book;
        $author = $review->user;

        return [
            'title' => trim((string) $review->title) !== ''
                ? (string) $review->title
                : ($author ? 'Reseña de @'.$author->username : 'Reseña'),
            'excerpt' => $this->excerpt($review->comment),
            'context' => $book ? 'En «'.$book->title.'»' : null,
            'url' => $book && ! $book->trashed() ? '/libro/'.$book->slug : null,
            'image' => $author?->avatar,
            'status' => 'Visible',
            'rating' => $review->rating !== null ? (int) $review->rating : null,
            'owner' => $this->person($author),
        ];
    }

    private function activityComment(ActivityComment $comment): array
    {
        $author = $comment->user;

        return [
            'title' => $author ? 'Comentario de @'.$author->username : 'Comentario',
            'excerpt' => $this->excerpt($comment->body),
            'context' => 'En una publicación de Comunidad',
            'url' => '/comunidad',
            'image' => $author?->avatar,
            'status' => 'Visible',
            'owner' => $this->person($author),
        ];
    }

    private function user(User $user): array
    {
        return [
            'title' => (string) $user->name,
            'context' => $user->username ? '@'.$user->username : null,
            'url' => $user->username ? '/u/'.$user->username : null,
            'image' => $user->avatar,
            'owner' => $this->person($user),
        ];
    }

    /** @return array{id:int, name:string, username:?string, avatar:?string}|null */
    private function person(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'username' => $user->username,
            'avatar' => $user->avatar,
        ];
    }

    private function excerpt(?string $text): ?string
    {
        $clean = str_replace(["\r\n", "\r"], "\n", strip_tags((string) $text));
        $clean = trim(preg_replace(['/[^\S\n]+/u', '/\n{3,}/u'], [' ', "\n\n"], $clean) ?? '');

        return $clean === '' ? null : mb_strimwidth($clean, 0, self::EXCERPT_MAX, '…');
    }
}
