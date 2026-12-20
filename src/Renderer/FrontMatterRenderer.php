<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusMarkdown\Renderer;

use Koh\SyliusAgentContracts\Context\AgentContext;
use Koh\SyliusAgentContracts\Provider\MarkdownFrontMatterContributorInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * Puts the fragments of every front-matter contributor into one YAML block
 * in front of a Markdown document.
 *
 * Contributors are independent of the provider that rendered the body: the
 * `agent:` block of Search for Agents belongs on a product page and on the
 * homepage alike. A document that already opens with front matter of its own
 * keeps it; the fragments are added inside that block, and a key the document
 * already sets wins over a contributor's.
 *
 * The renderer does not parse YAML. It guards the two ways a fragment could
 * damage the document instead: a document marker (`---`, `...`) on a line of
 * its own would end the block, and a repeated top-level key would make the
 * YAML ambiguous. Such a fragment is dropped and logged, as is one whose
 * contributor throws — a broken contributor costs its keys, never the page.
 */
final class FrontMatterRenderer
{
    private readonly LoggerInterface $logger;

    /** @param iterable<MarkdownFrontMatterContributorInterface> $contributors */
    public function __construct(
        private readonly iterable $contributors,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function apply(string $markdown, Request $request, AgentContext $context): string
    {
        [$existing, $body] = self::split($markdown);
        $seen = null === $existing ? [] : array_fill_keys(self::topLevelKeys($existing), true);

        $yaml = '';
        foreach ($this->contributors as $contributor) {
            $fragment = $this->fragment($contributor, $request, $context);
            if (null === $fragment) {
                continue;
            }

            $keys = self::topLevelKeys($fragment);
            $clash = array_intersect_key(array_fill_keys($keys, true), $seen);
            if ([] !== $clash) {
                $this->logger->warning('Front-matter fragment of {contributor} dropped: key {key} is already set.', [
                    'contributor' => $contributor::class,
                    'key' => implode(', ', array_keys($clash)),
                ]);
                continue;
            }

            $seen += array_fill_keys($keys, true);
            $yaml .= $fragment;
        }

        if ('' === $yaml) {
            return $markdown;
        }

        return "---\n".($existing ?? '').$yaml."---\n".(null === $existing ? "\n" : '').$body;
    }

    private function fragment(MarkdownFrontMatterContributorInterface $contributor, Request $request, AgentContext $context): ?string
    {
        try {
            $fragment = $contributor->frontMatter($request, $context);
        } catch (\Throwable $exception) {
            $this->logger->error('Front-matter contributor {contributor} failed: {exception}', [
                'contributor' => $contributor::class,
                'exception' => $exception,
            ]);

            return null;
        }

        if (null === $fragment) {
            return null;
        }

        $fragment = str_replace(["\r\n", "\r"], "\n", $fragment);
        if ('' === trim($fragment)) {
            return null;
        }
        if (!str_ends_with($fragment, "\n")) {
            $fragment .= "\n";
        }

        $valid = 1 === preg_match('//u', $fragment)
            && 0 === preg_match('/^(?:---|\.\.\.)[ \t]*$/m', $fragment)
            && 1 === preg_match('/^[^\s#\-]/', $fragment)
            && [] !== self::topLevelKeys($fragment);

        if (!$valid) {
            $this->logger->warning('Front-matter fragment of {contributor} dropped: not a YAML mapping fragment.', [
                'contributor' => $contributor::class,
            ]);

            return null;
        }

        return $fragment;
    }

    /**
     * @return array{?string, string} the existing front matter without fences
     *                                (or null) and the body after it
     */
    private static function split(string $markdown): array
    {
        if (1 !== preg_match('/\A---\n(.*?\n)?---[ \t]*(?:\n|\z)/s', $markdown, $match)) {
            return [null, $markdown];
        }

        return [$match[1] ?? '', substr($markdown, \strlen($match[0]))];
    }

    /**
     * The top-level keys of a YAML fragment, unquoted: lines that start in
     * column 0 with something other than a comment, a sequence dash or
     * whitespace and carry a key separator.
     *
     * @return list<string>
     */
    public static function topLevelKeys(string $yaml): array
    {
        preg_match_all('/^([^\s#\-"\'][^:\n]*?|"[^"\n]+"|\'[^\'\n]+\'):(?:[ \t]|$)/m', $yaml, $matches);

        return array_map(static fn (string $key): string => trim($key, " \t\"'"), $matches[1]);
    }
}
