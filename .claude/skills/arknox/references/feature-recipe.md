# Worked example: a posts feature

A complete, secure CRUD feature written the Arknox way. Copy the shape, not necessarily the names.

## 1. Generate

```bash
php arknox make:model Post -mf
php arknox make:request StorePostRequest
php arknox make:request UpdatePostRequest
php arknox make:policy PostPolicy --model=Post
php arknox make:controller PostController --resource --model=Post
php arknox make:test PostTest
```

## 2. Migration

```php
Schema::create('posts', function (Blueprint $table) {
    $table->id();
    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
    $table->string('title', 160);
    $table->string('slug')->unique();
    $table->text('body');
    $table->timestamp('published_at')->nullable()->index();
    $table->timestamps();
});
```

## 3. Model

```php
namespace App\Models;

use Arknox\Database\Eloquent\Factories\HasFactory;
use Arknox\Database\Eloquent\Model;
use Arknox\Database\Eloquent\Relations\BelongsTo;

class Post extends Model
{
    use HasFactory;

    protected $fillable = ['title', 'slug', 'body', 'published_at'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

Add `public function posts(): HasMany { return $this->hasMany(Post::class); }` to `User`.

## 4. Requests and policy

```php
class StorePostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:20000'],
        ];
    }
}
```

```php
class PostPolicy
{
    public function update(User $user, Post $post): bool
    {
        return $user->id === $post->user_id;
    }

    public function delete(User $user, Post $post): bool
    {
        return $user->id === $post->user_id;
    }
}
```

## 5. Controller

```php
namespace App\Http\Controllers;

use App\Http\Requests\StorePostRequest;
use App\Http\Requests\UpdatePostRequest;
use App\Models\Post;
use Arknox\Http\Request;

class PostController extends Controller
{
    public function index()
    {
        return view('posts.index', [
            'posts' => Post::with('user')->whereNotNull('published_at')->latest('published_at')->paginate(20),
        ]);
    }

    public function store(StorePostRequest $request)
    {
        $post = $request->user()->posts()->create([
            ...$request->validated(),
            'slug' => seo_slug($request->validated('title')).'-'.str()->random(6),
            'published_at' => now(),
        ]);

        return redirect()->route('posts.show', $post);
    }

    public function show(Post $post)
    {
        seo(['title' => $post->title, 'description' => str($post->body)->limit(155), 'type' => 'article']);

        return view('posts.show', compact('post'));
    }

    public function update(UpdatePostRequest $request, Post $post)
    {
        $this->authorize('update', $post);
        $post->update($request->validated());

        return redirect()->route('posts.show', $post);
    }

    public function destroy(Request $request, Post $post)
    {
        $this->authorize('delete', $post);
        $post->delete();

        return redirect()->route('posts.index');
    }
}
```

`App\Http\Controllers\Controller` must use `Arknox\Foundation\Auth\Access\AuthorizesRequests` for `$this->authorize()`; otherwise call `Gate::authorize('update', $post)`.

## 6. Routes

```php
Route::resource('posts', PostController::class)->only(['index', 'show']);

Route::middleware('auth')->group(function () {
    Route::resource('posts', PostController::class)->only(['store', 'update', 'destroy']);
});
```

## 7. View

```blade
@extends('layouts.main')

@section('content')
    <h1>{{ $post->title }}</h1>
    <p>{{ $post->body }}</p>

    @can('update', $post)
        <form method="POST" action="{{ route('posts.destroy', $post) }}">
            @csrf
            @method('DELETE')
            <button type="submit">Delete</button>
        </form>
    @endcan
@endsection
```

## 8. Tests

```php
namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use Arknox\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PostTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_publish_a_post(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/posts', ['title' => 'Hello', 'body' => 'World'])
            ->assertRedirect();

        $this->assertDatabaseHas('posts', ['title' => 'Hello', 'user_id' => $user->id]);
    }

    public function test_validation_rejects_an_empty_title(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/posts', ['title' => '', 'body' => 'World'])
            ->assertSessionHasErrors('title');
    }

    public function test_another_user_cannot_delete_the_post(): void
    {
        $post = Post::factory()->create();

        $this->actingAs(User::factory()->create())
            ->delete("/posts/{$post->id}")
            ->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $this->post('/posts', ['title' => 'Hello', 'body' => 'World'])->assertRedirect('/login');
    }
}
```

The guest test needs a route named `login`; the skeleton ships without authentication pages, so add them (or your own `login` route) before relying on the `auth` middleware.

Run `vendor/bin/phpunit`. The feature is done when the tests pass and `php arknox route:list` shows the expected routes.
