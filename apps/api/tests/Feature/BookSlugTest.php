<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookSlugTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_book_does_not_collide_with_a_deleted_one(): void
    {
        $author = Author::create(['name' => 'Miguel de Cervantes', 'slug' => 'miguel-de-cervantes']);
        $old = Book::create(['author_id' => $author->id, 'title' => 'Don Quijote de la Mancha', 'access_type' => 'free', 'file_type' => 'epub']);
        $old->delete();

        $new = Book::create(['author_id' => $author->id, 'title' => 'Don Quijote de la Mancha', 'access_type' => 'free', 'file_type' => 'epub']);

        $this->assertSame('don-quijote-de-la-mancha', $old->slug);
        $this->assertSame('don-quijote-de-la-mancha-1', $new->slug);
    }
}
