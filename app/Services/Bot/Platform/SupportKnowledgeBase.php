<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use Illuminate\Support\Facades\File;

/**
 * Jogos knowledge base for AI support. Sections live in resources/support/knowledge/*.md,
 * separate from bot handlers, so they can be updated together with the product.
 *
 * Section format:
 *   # Title
 *   <!-- keywords: stem1, stem2 | always -->
 *   body...
 */
final class SupportKnowledgeBase
{
    /** @var array<string, list<array{title: string, keywords: list<string>, always: bool, body: string}>> */
    private static array $cache = [];

    public static function compose(string $query, ?int $maxChars = null): string
    {
        $max = $maxChars ?? max(2000, (int) config('bot.ai_support_kb_max_chars', 14000));
        $haystack = mb_strtolower($query, 'UTF-8');
        $always = [];
        $matched = [];
        $rest = [];
        foreach (self::sections() as $index => $section) {
            $score = 0;
            foreach ($section['keywords'] as $keyword) {
                if ($keyword !== '' && str_contains($haystack, $keyword)) {
                    $score++;
                }
            }
            if ($section['always']) {
                $always[] = $section;
            } elseif ($score > 0) {
                $matched[] = ['score' => $score, 'index' => $index, 'section' => $section];
            } else {
                $rest[] = $section;
            }
        }
        usort($matched, static fn (array $a, array $b): int => [$b['score'], $a['index']] <=> [$a['score'], $b['index']]);

        $ordered = [...$always, ...array_column($matched, 'section'), ...$rest];
        $parts = [];
        $length = 0;
        foreach ($ordered as $section) {
            $text = '## '.$section['title']."\n".$section['body'];
            $size = mb_strlen($text, 'UTF-8') + 2;
            if ($length + $size > $max) {
                continue;
            }
            $parts[] = $text;
            $length += $size;
        }

        try {
            $livePlans = RevenueLimitService::knowledgeBaseSection();
            if ($livePlans !== '') {
                $parts[] = $livePlans;
            }
            $parts[] = WalletService::knowledgeBaseSection();
        } catch (\Throwable) {
            // Keep static KB working even when DB tables are unavailable.
        }

        return implode("\n\n", $parts);
    }

    public static function systemPrompt(): string
    {
        $path = resource_path('support/system_prompt.md');

        return File::exists($path) ? trim((string) File::get($path)) : '';
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** @return list<array{title: string, keywords: list<string>, always: bool, body: string}> */
    private static function sections(): array
    {
        $dir = (string) (config('bot.ai_support_kb_path') ?: resource_path('support/knowledge'));
        if (isset(self::$cache[$dir])) {
            return self::$cache[$dir];
        }
        $sections = [];
        $files = File::isDirectory($dir) ? File::glob(rtrim($dir, '/').'/*.md') : [];
        sort($files);
        foreach ($files as $file) {
            $raw = trim((string) File::get($file));
            if ($raw === '') {
                continue;
            }
            $title = basename($file, '.md');
            if (preg_match('/^#\s+(.+)$/m', $raw, $match)) {
                $title = trim($match[1]);
                $raw = trim((string) preg_replace('/^#\s+.+\R?/', '', $raw, 1));
            }
            $keywords = [];
            $always = false;
            if (preg_match('/<!--\s*keywords:\s*(.*?)\s*-->/su', $raw, $meta)) {
                foreach (explode('|', $meta[1]) as $i => $chunk) {
                    if ($i === 0) {
                        $keywords = array_values(array_filter(array_map(
                            static fn (string $k): string => mb_strtolower(trim($k), 'UTF-8'),
                            explode(',', $chunk),
                        )));
                    } elseif (trim($chunk) === 'always') {
                        $always = true;
                    }
                }
                $raw = trim((string) preg_replace('/<!--.*?-->\R?/su', '', $raw, 1));
            }
            $sections[] = ['title' => $title, 'keywords' => $keywords, 'always' => $always, 'body' => $raw];
        }

        return self::$cache[$dir] = $sections;
    }
}
