<?php

namespace App\Services\Profile;

use App\Support\Net\PublicUrlGuard;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads a business's own website for the profile draft: the home page and a few pages that usually say what a business
 * offers (about, services, prices, contact, FAQ). Same site only, at most MAX_PAGES pages, politely (robots.txt, our own
 * User-Agent, short timeouts).
 *
 * Safety: the owner's address is untrusted. Every request, redirects included, first passes PublicUrlGuard (public
 * addresses on ports 80/443 only) and connects to the address that was checked, never to a second DNS answer. Page
 * text is returned as data for the drafter, which treats it as untrusted too.
 */
class WebsiteCrawler
{
    public const MAX_PAGES = 8;

    public const MAX_REDIRECTS = 3;

    /** Bytes of one page that are read. */
    public const MAX_PAGE_BYTES = 153600;

    /** Characters of readable text kept per page. */
    public const MAX_TEXT_CHARS = 8000;

    private const USER_AGENT = 'BusinessOSBot/1.0 (+https://businessos.ge)';

    /** Words in a page address that mark the pages worth reading, the best first. */
    private const WANTED = ['service', 'price', 'pricing', 'prices', 'tarif', 'menu', 'about', 'contact', 'faq', 'hours', 'booking', 'treatment', 'procedure', 'team', 'location', 'servis', 'fasi', 'chvens', 'kontakt', 'shesaxeb', 'momsaxureba', 'ფასი', 'სერვის', 'კონტაქტ', 'ჩვენ'];

    private const SKIPPED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'pdf', 'zip', 'mp4', 'mp3', 'css', 'js', 'xml', 'json', 'doc', 'docx', 'xls', 'xlsx'];

    /** @var list<string> */
    private array $disallowed = [];

    /** @var list<string> */
    private array $allowed = [];

    public function __construct(private PublicUrlGuard $guard) {}

    /**
     * The readable text of the site's most useful pages. Empty when the address is not allowed, the site refuses
     * robots, or nothing could be read.
     *
     * @return list<array{url: string, text: string}>
     */
    public function crawl(string $url): array
    {
        $start = $this->guard->normalize($url);

        if ($start === null) {
            return [];
        }

        $host = $this->siteHost($start);
        $this->readRobots($start);

        if (! $this->robotsAllow($start)) {
            return [];
        }

        $home = $this->fetch($start);

        // A home page that redirects to another site is not this business's site.
        if ($home === null || $this->siteHost($home['url']) !== $host) {
            return [];
        }

        $pages = [['url' => $home['url'], 'text' => $this->readableText($home['body'])]];
        $seen = [$this->key($start) => true, $this->key($home['url']) => true];
        $candidates = [];

        foreach ([...$this->links($home['body'], $home['url']), ...$this->sitemapLinks($start)] as $link) {
            $normal = $this->sameSite($link, $host);

            if ($normal !== null && ! isset($seen[$this->key($normal)])) {
                $seen[$this->key($normal)] = true;
                $candidates[] = $normal;
            }
        }

        foreach ($this->ranked($candidates) as $candidate) {
            if (count($pages) >= self::MAX_PAGES) {
                break;
            }

            if (! $this->robotsAllow($candidate)) {
                continue;
            }

            $page = $this->fetch($candidate);

            // A redirect off the site is not followed into (fetch() already refuses private targets); keep to the site.
            if ($page !== null && $this->siteHost($page['url']) === $host) {
                $pages[] = ['url' => $page['url'], 'text' => $this->readableText($page['body'])];
            }
        }

        return array_values(array_filter($pages, fn (array $page): bool => $page['text'] !== ''));
    }

    /**
     * One page, as HTML. Follows up to MAX_REDIRECTS redirects, checking each target.
     *
     * @return array{url: string, body: string}|null
     */
    public function fetch(string $url, bool $html = true): ?array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $safe = $this->guard->normalize($url);

            if ($safe === null) {
                return null;
            }

            $parts = parse_url($safe);
            $host = (string) $parts['host'];
            $addresses = $this->guard->resolve($host);

            if ($addresses === []) {
                return null;
            }

            try {
                $response = $this->request($host, $addresses)->get($safe);
            } catch (\Throwable) {
                return null;
            }

            if ($response->redirect()) {
                $location = $response->header('Location');
                $url = $location === '' ? '' : $this->absolute($location, $safe);

                if ($url === '') {
                    return null;
                }

                continue;
            }

            if (! $response->successful()) {
                return null;
            }

            if ($html && ! $this->isHtml($response)) {
                return null;
            }

            return ['url' => $safe, 'body' => substr($response->body(), 0, self::MAX_PAGE_BYTES)];
        }

        return null;
    }

    /**
     * @param  list<string>  $addresses  What the guard checked: the connection goes to these, not to a new DNS answer
     */
    private function request(string $host, array $addresses): PendingRequest
    {
        $ip = $addresses[0];
        $ip = str_contains($ip, ':') ? '['.$ip.']' : $ip;

        return Http::withUserAgent(self::USER_AGENT)
            ->timeout(10)
            ->connectTimeout(5)
            ->accept('text/html,application/xhtml+xml,text/plain,application/xml;q=0.8')
            ->withOptions([
                'allow_redirects' => false,
                'curl' => defined('CURLOPT_RESOLVE') ? [CURLOPT_RESOLVE => ["{$host}:80:{$ip}", "{$host}:443:{$ip}"]] : [],
                'on_headers' => function ($response): void {
                    if ((int) $response->getHeaderLine('Content-Length') > 5 * self::MAX_PAGE_BYTES) {
                        throw new \RuntimeException('Page too large');
                    }
                },
            ]);
    }

    private function isHtml(Response $response): bool
    {
        $type = strtolower($response->header('Content-Type'));

        return $type === '' || str_contains($type, 'text/html') || str_contains($type, 'application/xhtml');
    }

    private function readRobots(string $start): void
    {
        $this->disallowed = [];
        $this->allowed = [];
        $parts = parse_url($start);
        $robots = $this->fetch($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').'/robots.txt', html: false);

        if ($robots === null) {
            return;
        }

        $applies = false;
        $specific = false;
        $generic = ['allow' => [], 'disallow' => []];
        $own = ['allow' => [], 'disallow' => []];
        $previousWasAgent = false;

        foreach (preg_split('/\R/', $robots['body']) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));

            if (! str_contains($line, ':')) {
                continue;
            }

            [$field, $value] = array_map(trim(...), explode(':', $line, 2));
            $field = strtolower($field);

            if ($field === 'user-agent') {
                $agent = strtolower($value);

                if (! $previousWasAgent) {
                    $applies = false;
                    $specific = false;
                }

                if ($agent === '*') {
                    $applies = true;
                } elseif ($agent !== '' && str_contains('businessosbot', $agent)) {
                    $applies = true;
                    $specific = true;
                }

                $previousWasAgent = true;

                continue;
            }

            $previousWasAgent = false;

            if ($applies && in_array($field, ['allow', 'disallow'], true) && $value !== '') {
                if ($specific) {
                    $own[$field][] = $value;
                } else {
                    $generic[$field][] = $value;
                }
            }
        }

        // Rules written for us win over the general ones.
        $rules = $own['allow'] !== [] || $own['disallow'] !== [] ? $own : $generic;
        $this->allowed = $rules['allow'];
        $this->disallowed = $rules['disallow'];
    }

    private function robotsAllow(string $url): bool
    {
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $blocked = $this->longestMatch($this->disallowed, $path);

        return $blocked === -1 || $this->longestMatch($this->allowed, $path) >= $blocked;
    }

    /**
     * Length of the longest rule that matches the path, -1 when none does. "*" matches anything, a final "$" ends the path.
     *
     * @param  list<string>  $rules
     */
    private function longestMatch(array $rules, string $path): int
    {
        $best = -1;

        foreach ($rules as $rule) {
            $pattern = '#^'.str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')).'#';

            if (preg_match($pattern, $path) === 1) {
                $best = max($best, strlen($rule));
            }
        }

        return $best;
    }

    /**
     * Addresses in the site's sitemap.xml (a plain one; a sitemap index is followed one level).
     *
     * @return list<string>
     */
    private function sitemapLinks(string $start): array
    {
        $parts = parse_url($start);
        $base = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $sitemap = $this->fetch($base.'/sitemap.xml', html: false);
        $links = [];

        if ($sitemap === null) {
            return [];
        }

        preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\s\]]+)#i', $sitemap['body'], $found);

        foreach (array_slice($found[1], 0, 200) as $location) {
            $location = html_entity_decode($location);

            if (str_ends_with(strtolower((string) parse_url($location, PHP_URL_PATH)), '.xml')) {
                $nested = count($links) < 100 ? $this->fetch($location, html: false) : null;

                if ($nested !== null) {
                    preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\s\]]+)#i', $nested['body'], $more);
                    array_push($links, ...array_map(html_entity_decode(...), array_slice($more[1], 0, 100)));
                }

                continue;
            }

            $links[] = $location;
        }

        return $links;
    }

    /**
     * @return list<string>
     */
    private function links(string $html, string $base): array
    {
        $document = $this->document($html);

        if ($document === null) {
            return [];
        }

        $links = [];

        foreach ((new DOMXPath($document))->query('//a[@href]') ?: [] as $anchor) {
            if ($anchor instanceof DOMElement) {
                $href = trim($anchor->getAttribute('href'));

                if ($href !== '' && ! preg_match('#^(mailto:|tel:|javascript:|\#)#i', $href)) {
                    $links[] = $this->absolute($href, $base);
                }
            }
        }

        return $links;
    }

    /**
     * The address on this site (or null), without fragment and without files that are not pages.
     */
    private function sameSite(string $url, string $host): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host']) || $this->hostKey($parts['host']) !== $host) {
            return null;
        }

        $extension = strtolower(pathinfo((string) ($parts['path'] ?? ''), PATHINFO_EXTENSION));

        if (in_array($extension, self::SKIPPED_EXTENSIONS, true)) {
            return null;
        }

        return $this->guard->normalize($url);
    }

    /**
     * The useful-looking pages first (by the words in their address), the rest in the order the site lists them.
     *
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function ranked(array $candidates): array
    {
        $score = function (string $url): int {
            $path = strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH)));

            foreach (self::WANTED as $rank => $word) {
                if (str_contains($path, $word)) {
                    return count(self::WANTED) - $rank;
                }
            }

            return 0;
        };

        $indexed = array_map(fn (string $url, int $index): array => [$url, $score($url), $index], $candidates, array_keys($candidates));
        usort($indexed, fn (array $a, array $b): int => [$b[1], $a[2]] <=> [$a[1], $b[2]]);

        return array_map(fn (array $row): string => $row[0], $indexed);
    }

    private function absolute(string $href, string $base): string
    {
        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }

        $parts = parse_url($base);
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($href, '//')) {
            return $parts['scheme'].':'.$href;
        }

        // Other schemes ("ftp:", "data:") are not pages.
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $href) === 1) {
            return '';
        }

        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }

        $directory = rtrim(dirname($parts['path'] ?? '/'), '/');

        return $origin.$directory.'/'.$href;
    }

    private function siteHost(string $url): string
    {
        return $this->hostKey((string) parse_url($url, PHP_URL_HOST));
    }

    private function hostKey(string $host): string
    {
        return preg_replace('/^www\./', '', strtolower($host)) ?? $host;
    }

    private function key(string $url): string
    {
        return rtrim(preg_replace('#^https?://(www\.)?#i', '', $url) ?? $url, '/');
    }

    private function document(string $html): ?DOMDocument
    {
        if (trim($html) === '') {
            return null;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
    }

    /**
     * What a visitor reads on the page: title and description, the business data a site declares for search engines
     * (JSON-LD), then the headings and text without scripts, styles and menus.
     */
    public function readableText(string $html): string
    {
        $document = $this->document($html);

        if ($document === null) {
            return '';
        }

        $xpath = new DOMXPath($document);
        $lines = [];
        $title = trim((string) $xpath->evaluate('string(//title)'));

        if ($title !== '') {
            $lines[] = 'Title: '.$title;
        }

        $description = trim((string) $xpath->evaluate('string(//meta[@name="description"]/@content)'));

        if ($description !== '') {
            $lines[] = 'Description: '.$description;
        }

        foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            array_push($lines, ...$this->structuredData($script->textContent));
        }

        foreach ($xpath->query('//script|//style|//noscript|//nav|//svg|//iframe|//form|//select|//template|//*[@hidden]|//*[@aria-hidden="true"]') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        $body = $document->getElementsByTagName('body')->item(0);

        if ($body !== null) {
            $lines[] = $this->textOf($body);
        }

        $text = implode("\n", $lines);
        $text = (string) preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/', "\n", $text);
        $text = trim((string) preg_replace("/\n{2,}/", "\n", $text));

        return mb_substr($text, 0, self::MAX_TEXT_CHARS);
    }

    private function textOf(DOMNode $node): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $text .= $child->textContent;
            } elseif ($child instanceof DOMElement) {
                $name = strtolower($child->tagName);
                $inner = $this->textOf($child);

                if (preg_match('/^h[1-6]$/', $name) === 1) {
                    $text .= "\n# ".trim($inner)."\n";
                } elseif ($name === 'br' || in_array($name, ['p', 'div', 'section', 'article', 'li', 'ul', 'ol', 'tr', 'table', 'header', 'footer', 'main', 'aside', 'address', 'dd', 'dt', 'dl', 'blockquote'], true)) {
                    $text .= "\n".$inner."\n";
                } elseif ($name === 'td' || $name === 'th') {
                    $text .= ' '.$inner.' ';
                } else {
                    $text .= $inner;
                }
            }
        }

        return $text;
    }

    /**
     * Facts from LocalBusiness / Organization data (JSON-LD): name, description, phone, address, hours, price range.
     *
     * @return list<string>
     */
    private function structuredData(string $json): array
    {
        $data = json_decode($json, true);

        if (! is_array($data)) {
            return [];
        }

        $items = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : (array_is_list($data) ? $data : [$data]);
        $lines = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $types = array_map('strval', (array) ($item['@type'] ?? []));

            if (array_filter($types, fn (string $type): bool => preg_match('/Business|Organization|Store|Salon|Clinic|Spa|Restaurant|Service|Dentist|Physician|Hospital|Gym|Center/i', $type) === 1) === []) {
                continue;
            }

            foreach (['name', 'description', 'telephone', 'email', 'priceRange', 'url'] as $field) {
                if (is_string($item[$field] ?? null) && trim($item[$field]) !== '') {
                    $lines[] = "{$field}: ".trim($item[$field]);
                }
            }

            $address = $item['address'] ?? null;

            if (is_array($address)) {
                $address = implode(', ', array_filter(array_map(fn (string $key): string => is_string($address[$key] ?? null) ? $address[$key] : '', ['streetAddress', 'addressLocality', 'addressRegion', 'addressCountry'])));
            }

            if (is_string($address) && trim($address) !== '') {
                $lines[] = 'address: '.trim($address);
            }

            foreach ((array) ($item['openingHours'] ?? []) as $hours) {
                if (is_string($hours)) {
                    $lines[] = 'openingHours: '.$hours;
                }
            }

            foreach ((array) ($item['openingHoursSpecification'] ?? []) as $spec) {
                if (is_array($spec)) {
                    $days = implode('/', array_map(fn (mixed $day): string => basename((string) (is_string($day) ? $day : '')), (array) ($spec['dayOfWeek'] ?? [])));
                    $lines[] = trim("openingHours: {$days} ".($spec['opens'] ?? '').'-'.($spec['closes'] ?? ''));
                }
            }
        }

        return $lines;
    }
}
