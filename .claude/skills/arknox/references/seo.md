# Traditional and AI SEO

Arknox registers an `seo` service, a `Seo` facade (`Arknox\Seo\Facades\Seo`) and the helpers `seo()`, `seo_meta()` and `seo_slug()`. Defaults come from `config/seo.php`.

## Per-page metadata

Set metadata in the controller, render it once in the layout's `<head>`:

```php
public function show(Post $post)
{
    seo([
        'title' => $post->title,
        'description' => str($post->excerpt)->limit(155),
        'canonical' => route('posts.show', $post),
        'image' => $post->cover_url,
        'type' => 'article',
        'json_ld' => [
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $post->title,
            'datePublished' => $post->published_at?->toIso8601String(),
        ],
    ]);

    return view('posts.show', compact('post'));
}
```

```blade
<head>
    {!! seo_meta() !!}
</head>
```

`seo_meta()` outputs `<title>`, description, keywords, canonical, robots, OpenGraph, Twitter Card and JSON-LD tags, escaped. It is safe to print with `{!! !!}` because the manager escapes every value.

Fluent API on `seo()`: `setTitle($title, $appendSiteName = true)`, `setDescription()`, `setKeywords()`, `setCanonical()`, `setRobots()`, `setImage()`, `setType()`, `setLocale()`, `setAuthor()`, `addMeta()`, `addOpenGraph()`, `addTwitter()`, `addAlternate($hreflang, $url)`, `addJsonLd(array)`.

Slugs: `seo_slug('Hello World!')` returns `hello-world`.

Under turbo the `seo` service is scoped, so metadata never leaks into the next request.

## Automatic endpoints

| URL | Content | Configure |
| :--- | :--- | :--- |
| `/robots.txt` | Crawl rules, AI crawler rules (`GPTBot`, `ClaudeBot`, `PerplexityBot`, `Google-Extended`...) and the sitemap URL | `seo.ai_seo.allow_ai_crawlers`, `seo.robots` |
| `/sitemap.xml` | Pages from `seo.sitemap.pages` plus every public `GET` route without parameters | `seo.sitemap.auto_discover_routes`, `seo.sitemap.excluded_prefixes` |
| `/llms.txt` | Markdown summary of the site for AI agents | `seo.ai_seo.title`, `summary`, `sections` |
| `/llms-full.txt` | Longer version including `seo.ai_seo.details` | same |

Set `APP_URL` correctly in production; canonical URLs and the sitemap are built from it. Exclude private areas (`/admin`, `/account`) with `seo.sitemap.excluded_prefixes`, and protect them with auth; robots rules are not access control.
