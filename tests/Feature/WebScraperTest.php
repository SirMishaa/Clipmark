<?php

use App\DataTransferObjects\PageMetadata;
use App\Services\WebScraper;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->scraper = new WebScraper;
});

it('extracts metadata from a page with Open Graph tags', function () {
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <title>Page Title</title>
                <meta property="og:title" content="OG Title">
                <meta property="og:description" content="OG Description">
                <meta property="og:image" content="https://example.com/image.jpg">
                <meta property="og:site_name" content="Example Site">
                <meta name="author" content="John Doe">
            </head>
            <body></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata)->toBeInstanceOf(PageMetadata::class)
        ->and($metadata->title)->toBe('OG Title')
        ->and($metadata->description)->toBe('OG Description')
        ->and($metadata->image)->toBe('https://example.com/image.jpg')
        ->and($metadata->siteName)->toBe('Example Site')
        ->and($metadata->author)->toBe('John Doe');
});

it('falls back to title tag when og:title is missing', function () {
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <title>Fallback Title</title>
                <meta name="description" content="Meta Description">
            </head>
            <body></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBe('Fallback Title')
        ->and($metadata->description)->toBe('Meta Description');
});

it('extracts Twitter card metadata as fallback', function () {
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <meta name="twitter:title" content="Twitter Title">
                <meta name="twitter:description" content="Twitter Description">
                <meta name="twitter:image" content="https://example.com/twitter-image.jpg">
            </head>
            <body></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBe('Twitter Title')
        ->and($metadata->description)->toBe('Twitter Description')
        ->and($metadata->image)->toBe('https://example.com/twitter-image.jpg');
});

it('decodes HTML entities in extracted content', function () {
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <meta property="og:title" content="Title with &amp; ampersand &quot;quotes&quot;">
                <meta property="og:description" content="Description with &#39;apostrophe&#39;">
            </head>
            <body></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBe('Title with & ampersand "quotes"')
        ->and($metadata->description)->toBe("Description with 'apostrophe'");
});

it('returns empty metadata when request fails', function () {
    Http::fake([
        'https://example.com/article' => Http::response('', 404),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBeNull()
        ->and($metadata->description)->toBeNull()
        ->and($metadata->image)->toBeNull();
});

it('returns empty metadata on connection error', function () {
    Http::fake([
        'https://example.com/article' => fn () => throw new Exception('Connection refused'),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBeNull()
        ->and($metadata->description)->toBeNull();
});

it('sends proper browser-like headers', function () {
    Http::fake();

    $this->scraper->extractMetadata('https://example.com/article');

    Http::assertSent(function ($request) {
        return str_contains($request->header('User-Agent')[0], 'Mozilla/5.0')
            && str_contains($request->header('Accept')[0], 'text/html');
    });
});

it('normalizes whitespace in extracted content', function () {
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <meta property="og:title" content="Title   with    extra   spaces">
                <meta property="og:description" content="Description
                with
                newlines">
            </head>
            <body></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBe('Title with extra spaces')
        ->and($metadata->description)->toBe('Description with newlines');
});

it('handles pages with minimal metadata', function () {
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <title>Just a Title</title>
            </head>
            <body><p>Content</p></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBe('Just a Title')
        ->and($metadata->description)->toBeNull()
        ->and($metadata->image)->toBeNull();
});

it('prefers og:title over title tag', function () {
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <title>HTML Title</title>
                <meta property="og:title" content="OG Title">
            </head>
            <body></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBe('OG Title');
});

it('cleanText performs within acceptable time', function () {
    $scraper = new ReflectionClass(WebScraper::class);
    $method = $scraper->getMethod('cleanText');
    $instance = new WebScraper;

    // Mix of ASCII and CJK with various Unicode whitespace
    $samples = [
        'Simple ASCII text with    multiple   spaces',
        '日本語　タイトル　テスト',
        'Mixed content 中文 with émojis 🎉 and   spaces',
        str_repeat('Long text with spaces ', 100),
    ];

    $iterations = 1000;
    $start = hrtime(true);

    for ($i = 0; $i < $iterations; $i++) {
        foreach ($samples as $sample) {
            $method->invoke($instance, $sample);
        }
    }

    $elapsed = (hrtime(true) - $start) / 1_000_000; // Convert to ms
    $perCall = $elapsed / ($iterations * count($samples));

    // Baseline: should complete 4000 calls in under 100ms (~25μs per call)
    expect($elapsed)->toBeLessThan(100, "Total time: {$elapsed}ms, per call: {$perCall}ms");
});

it('handles CJK text with Unicode whitespace and normalization', function () {
    // Contains: ideographic space (U+3000), non-breaking space (U+00A0), combining accents
    Http::fake([
        'https://example.com/article' => Http::response(<<<'HTML'
            <!DOCTYPE html>
            <html>
            <head>
                <meta property="og:title" content="日本語　タイトル　テスト">
                <meta property="og:description" content="中文描述　测试 内容">
                <meta property="og:site_name" content="サイト名">
                <meta name="author" content="作者：田中太郎">
            </head>
            <body></body>
            </html>
            HTML
        ),
    ]);

    $metadata = $this->scraper->extractMetadata('https://example.com/article');

    expect($metadata->title)->toBe('日本語 タイトル テスト')
        ->and($metadata->description)->toBe('中文描述 测试 内容')
        ->and($metadata->siteName)->toBe('サイト名')
        ->and($metadata->author)->toBe('作者：田中太郎');
});
