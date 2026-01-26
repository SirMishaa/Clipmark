<?php

namespace App\Services;

use App\DataTransferObjects\PageMetadata;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Normalizer;
use Symfony\Component\DomCrawler\Crawler;

class WebScraper
{
    private const string USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const int TIMEOUT_SECONDS = 10;

    private const int MAX_BODY_SIZE = 1024 * 1024; // 1024KB limit for HTML

    /**
     * Extract page metadata from a URL using DOM parsing.
     */
    public function extractMetadata(string $url): PageMetadata
    {
        try {
            $html = $this->fetchHtml($url);

            if ($html === null) {
                return $this->emptyMetadata();
            }

            return $this->parseHtml($html);
        } catch (Exception $e) {
            Log::warning('WebScraper failed to extract metadata', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
            report($e);

            return $this->emptyMetadata();
        }
    }

    /**
     * Fetch HTML content from URL with proper headers.
     */
    private function fetchHtml(string $url): ?string
    {
        $response = Http::timeout(self::TIMEOUT_SECONDS)
            ->withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
                'Accept-Language' => 'en-US,en;q=0.5',
                'Accept-Encoding' => 'gzip, deflate',
                'Connection' => 'keep-alive',
                'Upgrade-Insecure-Requests' => '1',
            ])
            ->get($url);

        if (! $response->successful()) {
            Log::warning('WebScraper received non-successful response', [
                'url' => $url,
                'status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->body();

        // Limit body size to prevent memory issues
        if (strlen($body) > self::MAX_BODY_SIZE) {
            $body = substr($body, 0, self::MAX_BODY_SIZE);
        }

        return $body;
    }

    /**
     * Parse HTML and extract metadata using DOM Crawler.
     */
    private function parseHtml(string $html): PageMetadata
    {
        $crawler = new Crawler($html);

        return new PageMetadata(
            title: $this->extractTitle($crawler),
            description: $this->extractDescription($crawler),
            image: $this->extractImage($crawler),
            siteName: $this->extractSiteName($crawler),
            author: $this->extractAuthor($crawler),
        );
    }

    /**
     * Extract page title with fallback strategy.
     */
    private function extractTitle(Crawler $crawler): ?string
    {
        // Priority: og:title > twitter:title > <title>
        $selectors = [
            'meta[property="og:title"]' => 'content',
            'meta[name="twitter:title"]' => 'content',
            'title' => '_text',
        ];

        return $this->extractFirstMatch($crawler, $selectors);
    }

    /**
     * Extract page description with fallback strategy.
     */
    private function extractDescription(Crawler $crawler): ?string
    {
        // Priority: og:description > twitter:description > meta description
        $selectors = [
            'meta[property="og:description"]' => 'content',
            'meta[name="twitter:description"]' => 'content',
            'meta[name="description"]' => 'content',
        ];

        return $this->extractFirstMatch($crawler, $selectors);
    }

    /**
     * Extract featured image URL with fallback strategy.
     */
    private function extractImage(Crawler $crawler): ?string
    {
        // Priority: og:image > twitter:image > twitter:image:src
        $selectors = [
            'meta[property="og:image"]' => 'content',
            'meta[property="og:image:url"]' => 'content',
            'meta[name="twitter:image"]' => 'content',
            'meta[name="twitter:image:src"]' => 'content',
        ];

        return $this->extractFirstMatch($crawler, $selectors);
    }

    /**
     * Extract site name.
     */
    private function extractSiteName(Crawler $crawler): ?string
    {
        $selectors = [
            'meta[property="og:site_name"]' => 'content',
            'meta[name="application-name"]' => 'content',
        ];

        return $this->extractFirstMatch($crawler, $selectors);
    }

    /**
     * Extract author information.
     */
    private function extractAuthor(Crawler $crawler): ?string
    {
        $selectors = [
            'meta[name="author"]' => 'content',
            'meta[property="article:author"]' => 'content',
            'meta[name="twitter:creator"]' => 'content',
            'a[rel="author"]' => '_text',
        ];

        return $this->extractFirstMatch($crawler, $selectors);
    }

    /**
     * Try multiple selectors and return the first non-empty match.
     *
     * @param  array<string, string>  $selectors  Map of CSS selector => attribute name ('_text' for text content)
     */
    private function extractFirstMatch(Crawler $crawler, array $selectors): ?string
    {
        foreach ($selectors as $selector => $attribute) {
            try {
                $node = $crawler->filter($selector)->first();

                if ($node->count() === 0) {
                    continue;
                }

                $value = $attribute === '_text'
                    ? $node->text()
                    : $node->attr($attribute);

                if ($value !== null && trim($value) !== '') {
                    return $this->cleanText($value);
                }
            } catch (Exception) {
                continue;
            }
        }

        return null;
    }

    /**
     * Clean and normalize extracted text.
     */
    private function cleanText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        /** Handle Unicode normalization if non-ASCII characters are present */
        if (preg_match('/[^\x00-\x7F]/', $text)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
        }
        $text = preg_replace('/[\p{Z}\s]+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Return empty metadata object.
     */
    private function emptyMetadata(): PageMetadata
    {
        return new PageMetadata(
            title: null,
            description: null,
            image: null,
            siteName: null,
            author: null,
        );
    }
}
