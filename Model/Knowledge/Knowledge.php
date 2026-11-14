<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Knowledge;

use Byte8\PlentyHorizon\Api\KnowledgeInterface;
use Magento\Framework\Module\Dir\Reader;

/**
 * @inheritDoc
 *
 * Document format (`docs/knowledge/*.md`):
 *
 *     # Document title
 *     Module: module-plenty-item
 *     Tags: export, barcode
 *
 *     ## Section title
 *     Body until the next `##` heading.
 *
 * Ranking: every query token of three letters or more (minus a short list of
 * English and German stop words) scores 4 for a title hit, 3 for a tag hit,
 * 1 per body occurrence (up to 3), and a five-letter prefix match counts
 * half as much, so "liefern" finds "liefert" and "Packstation" finds
 * "Packstationen".
 */
class Knowledge implements KnowledgeInterface
{
    public const MODULE_NAME = 'Byte8_PlentyHorizon';
    public const DIRECTORY = 'docs/knowledge';

    private const STOP_WORDS = [
        'the', 'and', 'for', 'with', 'not', 'you', 'are', 'this', 'that', 'from', 'when', 'what', 'why', 'how', 'does',
        'into', 'has', 'have', 'was', 'were', 'but', 'can', 'all', 'any', 'its', 'our', 'your', 'one', 'use',
        'der', 'die', 'das', 'und', 'ist', 'nicht', 'mit', 'von', 'für', 'ein', 'eine', 'auf', 'den', 'dem', 'des',
        'sich', 'wird', 'werden', 'bei', 'oder', 'auch', 'kann', 'sind', 'wie', 'was', 'noch', 'nur', 'zum', 'zur',
        'error', 'failed', 'exception', 'message', 'plenty', 'plentyone', 'magento', 'product', 'products',
    ];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $sections = null;

    public function __construct(
        private readonly Reader $moduleReader
    ) {
    }

    /**
     * @inheritDoc
     */
    public function search(string $query, int $limit = 5): array
    {
        $tokens = $this->tokenise($query);
        if (!$tokens) {
            return [];
        }

        $scored = [];
        foreach ($this->load() as $section) {
            $score = $this->score($section, $tokens);
            if ($score > 0) {
                $scored[] = $section + ['score' => $score];
            }
        }

        usort($scored, static fn (array $a, array $b) => $b['score'] <=> $a['score'] ?: strcmp($a['id'], $b['id']));

        return array_slice($scored, 0, max(1, $limit));
    }

    /**
     * @inheritDoc
     */
    public function listSections(): array
    {
        return array_values(array_map(
            static fn (array $s) => array_intersect_key($s, array_flip(['id', 'title', 'doc_title', 'module', 'tags'])),
            $this->load()
        ));
    }

    /**
     * @inheritDoc
     */
    public function getSection(string $id): ?array
    {
        return $this->load()[$id] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function load(): array
    {
        if ($this->sections !== null) {
            return $this->sections;
        }

        $this->sections = [];
        $dir = rtrim($this->moduleReader->getModuleDir('', self::MODULE_NAME), '/') . '/' . self::DIRECTORY;
        $files = is_dir($dir) ? glob($dir . '/*.md') ?: [] : [];
        sort($files);

        foreach ($files as $file) {
            $content = file_get_contents($file);
            if ($content === false) {
                continue;
            }
            foreach ($this->parse(basename($file, '.md'), $content) as $section) {
                $this->sections[$section['id']] = $section;
            }
        }

        return $this->sections;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parse(string $name, string $content): array
    {
        $docTitle = $name;
        $module = null;
        $tags = [];
        $sections = [];
        $current = null;
        $usedSlugs = [];

        foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
            if ($current === null) {
                if (preg_match('/^#\s+(.+)$/', $line, $m)) {
                    $docTitle = trim($m[1]);
                    continue;
                }
                if (preg_match('/^Module:\s*(.+)$/i', $line, $m)) {
                    $module = trim($m[1]);
                    continue;
                }
                if (preg_match('/^Tags:\s*(.+)$/i', $line, $m)) {
                    $tags = array_values(array_filter(array_map('trim', explode(',', strtolower($m[1])))));
                    continue;
                }
            }

            if (preg_match('/^##\s+(.+)$/', $line, $m)) {
                if ($current !== null) {
                    $sections[] = $this->finish($current);
                }
                $slug = $this->slug($m[1]);
                while (isset($usedSlugs[$slug])) {
                    $slug .= '-2';
                }
                $usedSlugs[$slug] = true;
                $current = [
                    'id' => $name . '#' . $slug,
                    'file' => $name,
                    'doc_title' => $docTitle,
                    'title' => trim($m[1]),
                    'module' => $module,
                    'tags' => $tags,
                    'body' => '',
                ];
                continue;
            }

            if ($current !== null) {
                $current['body'] .= $line . "\n";
            }
        }

        if ($current !== null) {
            $sections[] = $this->finish($current);
        }

        return $sections;
    }

    /**
     * @param array<string, mixed> $section
     * @return array<string, mixed>
     */
    private function finish(array $section): array
    {
        $section['body'] = trim($section['body']);
        $section['_title_tokens'] = $this->tokenise($section['title']);
        $section['_body_lower'] = mb_strtolower($section['body']);

        return $section;
    }

    /**
     * @param array<string, mixed> $section
     * @param string[] $tokens
     */
    private function score(array $section, array $tokens): int
    {
        $score = 0;
        $titleTokens = $section['_title_tokens'] ?? [];
        $body = $section['_body_lower'] ?? '';
        $tags = $section['tags'] ?? [];

        foreach ($tokens as $token) {
            $exact = 0;
            if (in_array($token, $titleTokens, true)) {
                $exact += 4;
            }
            if (in_array($token, $tags, true)) {
                $exact += 3;
            }
            $exact += min(3, substr_count($body, $token));
            if ($exact > 0) {
                $score += $exact;
                continue;
            }

            if (mb_strlen($token) >= 5) {
                $prefix = mb_substr($token, 0, 5);
                foreach ($titleTokens as $titleToken) {
                    if (str_starts_with($titleToken, $prefix)) {
                        $score += 2;
                        break;
                    }
                }
                if (substr_count($body, $prefix) > 0) {
                    $score += 1;
                }
            }
        }

        return $score;
    }

    /**
     * @return string[]
     */
    private function tokenise(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}_:-]+/u', mb_strtolower($text)) ?: [];
        $tokens = [];
        foreach ($words as $word) {
            $word = trim($word, '_:-');
            if (mb_strlen($word) >= 3 && !in_array($word, self::STOP_WORDS, true)) {
                $tokens[$word] = true;
            }
        }

        // Numeric tokens ("2026", "429") become integer keys; the scorer needs strings.
        return array_map('strval', array_keys($tokens));
    }

    private function slug(string $title): string
    {
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $title) ?? $title, '-'));

        return $slug !== '' ? $slug : 'section';
    }
}
