<?php

declare(strict_types=1);

namespace Magna\Docs\Seo;

use DateTimeImmutable;
use Illuminate\Support\Facades\Storage;
use Magna\Docs\Models\DocPage;
use Magna\Seo\Contracts\SeoSubjectSource;
use Magna\Seo\Enums\SubjectType;
use Magna\Seo\Subjects\SeoCrumb;
use Magna\Seo\Subjects\SeoImage;
use Magna\Seo\Subjects\SeoSubject;

/**
 * Maps docs pages into the SEO subject model. This is the whole of the docs↔SEO
 * integration surface: docs registers it into the SEO source registry (guarded by
 * class_exists, so docs never hard-depends on SEO), and everything else — meta,
 * schema, sitemaps — flows from the subjects it produces.
 *
 * A page's own meta_title / meta_description are treated as author overrides at
 * the call site, not here, so this source only carries the page's content facts.
 */
final class DocsSubjectSource implements SeoSubjectSource
{
    public function handle(): string
    {
        return 'docs';
    }

    public function label(): string
    {
        return 'Documentation';
    }

    public function resolve(string $id): ?SeoSubject
    {
        $page = DocPage::query()
            ->where('slug', $id)
            ->where('status', 'published')
            ->first();

        if ($page === null) {
            return null;
        }

        return $this->build($page, 'en', (string) $page->title, $this->plainText((string) $page->content));
    }

    public function chunk(callable $callback, int $size = 500): void
    {
        DocPage::query()
            ->where('status', 'published')
            ->chunk($size, function ($pages) use ($callback): void {
                $subjects = [];
                foreach ($pages as $page) {
                    $subjects[] = $this->build($page, 'en', (string) $page->title, $this->plainText((string) $page->content));
                }
                $callback($subjects);
            });
    }

    public function modelClass(): ?string
    {
        return DocPage::class;
    }

    /**
     * Build a subject from a page in a given locale. The rendered title and body
     * are passed in because the controller has already resolved the requested
     * translation, so this never re-queries for it.
     */
    public function build(DocPage $page, string $locale, string $title, string $plainText): SeoSubject
    {
        return new SeoSubject(
            key: 'docs:'.$page->slug,
            type: SubjectType::Doc,
            url: $this->pageUrl($page->slug),
            title: $title,
            locale: $locale,
            indexable: $page->status === 'published',
            updatedAt: DateTimeImmutable::createFromInterface($page->updated_at),
            plainText: $plainText,
            excerpt: filled($page->excerpt) ? (string) $page->excerpt : null,
            publishedAt: $page->published_at !== null
                ? DateTimeImmutable::createFromInterface($page->published_at)
                : null,
            alternates: $this->alternates($page),
            images: $this->images($page),
            breadcrumbs: $this->breadcrumbs($page),
            // Without this, every consumer that bulk-loads per-page SEO overrides
            // finds none: the repository keys on model class and id, and
            // modelClass() alone is not enough to look one up. It cost the SEO
            // content list its saved titles, descriptions, focus keywords and
            // cached scores, and made every docs row read-only.
            modelId: (string) $page->getKey(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function alternates(DocPage $page): array
    {
        $base = $this->pageUrl($page->slug);
        $alternates = ['en' => $base];

        /** @var list<string> $locales */
        $locales = $page->translations()->pluck('locale')->all();
        foreach ($locales as $locale) {
            $alternates[$locale] = $base.'?lang='.$locale;
        }

        return $alternates;
    }

    /**
     * @return list<SeoImage>
     */
    private function images(DocPage $page): array
    {
        $path = is_string($page->featured_image) ? trim($page->featured_image) : '';
        if ($path === '') {
            return [];
        }

        return [new SeoImage(url: Storage::disk('public')->url($path))];
    }

    /**
     * @return list<SeoCrumb>
     */
    private function breadcrumbs(DocPage $page): array
    {
        $crumbs = [];
        foreach ($page->breadcrumb() as $crumb) {
            $crumbs[] = new SeoCrumb(
                label: (string) ($crumb['title'] ?? ''),
                url: $this->pageUrl((string) ($crumb['slug'] ?? '')),
            );
        }

        return $crumbs;
    }

    /**
     * Absolute URL for a docs page. Built from the fixed /docs/{slug} structure
     * rather than the named route, so it resolves the same in web, console and
     * queue contexts (e.g. sitemap generation) without depending on route
     * registration order.
     */
    private function pageUrl(string $slug): string
    {
        return url('docs/'.$slug);
    }

    private function plainText(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags($html)) ?? '');
    }
}
