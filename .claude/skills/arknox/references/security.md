# Security checklist with examples

Apply every item to new code and to code you touch.

## Input validation

```php
class StorePostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Post::class);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:20000'],
            'cover' => ['nullable', 'image', 'mimes:jpg,png,webp', 'max:2048'],
            'tags' => ['array', 'max:10'],
            'tags.*' => ['integer', 'exists:tags,id'],
        ];
    }
}
```

Use `$request->validated()` downstream, never `$request->all()`.

## Authorization

```php
class PostPolicy
{
    public function update(User $user, Post $post): bool
    {
        return $user->id === $post->user_id;
    }
}
```

```php
public function update(UpdatePostRequest $request, Post $post)
{
    $this->authorize('update', $post);
    $post->update($request->validated());

    return redirect()->route('posts.show', $post);
}
```

Scope queries to the current user or tenant: `$request->user()->posts()->findOrFail($id)`, not `Post::findOrFail($id)`.

## Mass assignment

```php
protected $fillable = ['title', 'body'];
```

Never include `user_id`, `is_admin`, `role`, prices or balances in `$fillable` when they come from user input; set them explicitly.

## SQL injection

```php
$allowed = ['created_at', 'title'];
$sort = in_array($request->query('sort'), $allowed, true) ? $request->query('sort') : 'created_at';

Post::where('status', $request->query('status'))->orderBy($sort)->paginate(20);
```

Bindings for raw fragments: `whereRaw('lower(email) = ?', [strtolower($email)])`. Never concatenate input into SQL.

## XSS

- `{{ $value }}` escapes. `{!! $value !!}` does not; use it only for trusted HTML (or sanitize with a maintained HTML purifier first).
- In JavaScript contexts use `@js($value)` or `Js::from($value)`.
- Set a Content-Security-Policy in production: `SECURITY_CSP="default-src 'self'; img-src 'self' data:; script-src 'self'"` (add your CDN and Vite dev server origins as needed).

## CSRF and sessions

- `@csrf` in every form; `@method('PUT')` for method spoofing.
- Regenerate the session on login (`$request->session()->regenerate()`) and invalidate it on logout.
- Cookies are encrypted and `HttpOnly` by default; set `SESSION_SECURE_COOKIE=true` behind HTTPS.

## Authentication and secrets

- `Hash::make()` / `Hash::check()`; never store or log plain passwords or tokens.
- `throttle:5,1` (or a named `RateLimiter`) on login, password reset, OTP and registration routes.
- Secrets only in `.env`; read them through `config()` (never `env()` outside config files, because `config:cache` makes `env()` return null).
- Production: `APP_ENV=production`, `APP_DEBUG=false`, a unique `APP_KEY`.

## Files

```php
$path = $request->file('cover')->store('covers', 'public');
```

Validate type and size first, store under generated names, and serve private files through a controller that checks authorization (`Storage::download()`).

## HTTP headers and transport

- The `web` group sends `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy` and `Cross-Origin-Opener-Policy` (from `config/security.php`).
- HSTS is sent automatically on HTTPS requests; terminate TLS at the proxy and configure trusted proxies in `bootstrap/app.php` (`$middleware->trustProxies(at: '*')` only when the proxy is yours).

## Outbound requests (SSRF)

When fetching user-supplied URLs with `Http::`, allow only `https` and an allowlist of hosts; never fetch internal addresses (`127.0.0.1`, `169.254.169.254`, private ranges).

## Logging, errors, dependencies

- Do not log request bodies that can contain passwords, tokens or personal data.
- Keep `composer.lock` committed; run `composer audit` and `npm audit` before releases.
- Write a Feature test for each authorization rule: the owner can, another user gets 403, a guest is redirected to login.
