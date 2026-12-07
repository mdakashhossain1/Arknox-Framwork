<?php

namespace Tests\Feature;

use Tests\TestCase;

class SeoTest extends TestCase
{
    public function test_robots_txt_lists_ai_crawlers_and_the_sitemap(): void
    {
        $this->get('/robots.txt')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('GPTBot')
            ->assertSee('Sitemap:');
    }

    public function test_sitemap_is_generated_from_routes(): void
    {
        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee('<urlset', false);
    }

    public function test_llms_txt_is_served_as_markdown(): void
    {
        $this->get('/llms.txt')->assertOk()->assertSee('# ', false);
        $this->get('/llms-full.txt')->assertOk();
    }
}
